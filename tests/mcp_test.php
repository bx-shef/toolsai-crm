<?php declare(strict_types=1);

/**
 * REST и MCP: манифест инструмента toolsai_manager_scores по праву reports.all,
 * разбор аргументов, рейтинг менеджеров, право в самом методе (не только в
 * манифесте), регистрация методов в области shef_toolsaicrm.
 */

namespace Bitrix\Rest
{
	if(!class_exists(RestException::class))
	{
		class RestException extends \Exception
		{
			public function __construct(string $message = '', public readonly string $restCode = '', public readonly string $status = '')
			{
				parent::__construct($message);
			}
		}
	}
}

namespace
{
if(!class_exists('CRestServer'))
{
	class CRestServer
	{
		public const STATUS_WRONG_REQUEST = '400 Bad Request';
		public const STATUS_FORBIDDEN = '403 Forbidden';
		public const STATUS_NOT_FOUND = '404 Not Found';
		public const STATUS_INTERNAL = '500 Internal Server Error';
	}
}

$root = dirname(__DIR__);

require_once $root.'/tests/stub/autoload.php';
require_once $root.'/tests/assert.php';

use Bitrix\Rest\RestException;
use Shef\ToolsAiCrm\Integration\Rest\Service;
use Shef\ToolsAiCrm\Rest\McpQuery;
use Shef\ToolsAiCrm\Rest\McpTools;
use Shef\ToolsAiCrm\Rest\Period;

/** Service с подставными правом и данными: портала у теста нет. */
class RestAs extends Service
{
	public static bool $all = true;
	/** @var list<array{user: int, count: int, avg: float, min: int}> */
	public static array $scores = [];
	public static bool $truncated = false;
	public static ?array $department = null;
	public static int $reads = 0;

	protected static function canReportsAll(): bool
	{
		return static::$all;
	}

	/** @var array<string, bool> */
	public static array $actions = [];
	public static int $user = 7;
	/** @var array<string, array{title: string, assigned: int, ack: ?string, canUpdate: bool}> ключ «тип:ID» — записи, читаемые сотрудником */
	public static array $records = [];
	public static array $risk = [];
	public static array $escalated = [];
	public static array $history = [];
	public static array $managerRows = [];
	public static ?array $verdict = null;
	public static array $run = ['status' => 'done', 'reason' => '', 'message' => 'Риск 80%.'];
	public static int $runs = 0;
	public static bool $busy = false;
	public static array $idem = [];
	public static ?string $mark = null;
	public static array $markResult = ['error' => null, 'code' => '', 'value' => '7|1800000000'];
	public static int $marks = 0;
	public static array $lastMarkArgs = [];

	protected static function canAction(string $action): bool
	{
		return static::$actions[$action] ?? false;
	}

	protected static function userId(): int
	{
		if(static::$user <= 0)
		{
			throw new RestException('нет сотрудника', 'ACCESS_DENIED', CRestServer::STATUS_FORBIDDEN);
		}

		return static::$user;
	}

	protected static function record(int $userId, int $entityTypeId, int $id, bool $forUpdate): ?array
	{
		$r = static::$records[$entityTypeId.':'.$id] ?? null;

		return $r === null || ($forUpdate && !$r['canUpdate']) ? null : $r;
	}

	protected static function visible(int $userId, int $entityTypeId, array $ids, bool $withAck = false): array
	{
		$result = [];
		foreach($ids as $id)
		{
			if(isset(static::$records[$entityTypeId.':'.$id]))
			{
				$result[$id] = static::$records[$entityTypeId.':'.$id];
			}
		}

		return $result;
	}

	protected static function recordUrl(int $entityTypeId, int $id): string
	{
		return 'https://portal.example/crm/'.$entityTypeId.'/'.$id.'/';
	}

	protected static function lastVerdict(int $entityTypeId, int $id): ?array
	{
		return static::$verdict;
	}

	protected static function runAnalysis(int $entityTypeId, int $id): array
	{
		static::$runs++;

		return static::$run;
	}

	protected static function currentMark(\Shef\ToolsAiCrm\Analysis\EntityType $type, int $id, string $role): ?string
	{
		return static::$mark;
	}

	protected static function applyMark(\Shef\ToolsAiCrm\Analysis\EntityType $type, int $id, string $role, int $userId, string $reason): array
	{
		static::$marks++;
		static::$lastMarkArgs = [$id, $role, $userId, $reason];

		return static::$markResult;
	}

	protected static function locked(string $key, \Closure $work): ?array
	{
		return static::$busy ? null : $work();
	}

	protected static function idemGet(string $key): ?array
	{
		return static::$idem[$key] ?? null;
	}

	protected static function idemSet(string $key, array $data): void
	{
		static::$idem[$key] = $data;
	}

	protected static function riskCandidates(array $args, int $limit): array
	{
		return array_values(array_filter(static::$risk, static fn(array $r): bool => $r['RISK'] >= $args['minRisk']
			&& ($args['managerId'] <= 0 || $r['ASSIGNED'] === $args['managerId'])));
	}

	protected static function escalationRows(int $limit): array
	{
		return static::$escalated;
	}

	protected static function historyRows(int $entityTypeId, int $id, int $offset, int $limit): array
	{
		return ['total' => count(static::$history), 'rows' => array_slice(static::$history, $offset, $limit)];
	}

	protected static function managerRows(array $args, int $limit): array
	{
		return static::$managerRows;
	}

	protected static function scores(array $args): array
	{
		static::$reads++;

		return ['scores' => static::$scores, 'truncated' => static::$truncated];
	}

	protected static function departmentUsers(int $department): ?array
	{
		return $department > 0 ? static::$department : null;
	}

	protected static function names(array $ids): array
	{
		return array_intersect_key([1 => 'Иванов Пётр', 2 => 'Сидоров Олег'], array_flip($ids));
	}

	protected static function host(): string
	{
		return 'https://portal.example';
	}
}

$call = static function(string $method, array $query = []): array
{
	try
	{
		return ['ok' => RestAs::$method($query)];
	}
	catch(RestException $e)
	{
		return ['error' => $e->restCode, 'message' => $e->getMessage(), 'status' => $e->status];
	}
};
$now = new DateTimeImmutable('2026-11-10 12:00:00');

Check::group('манифест');
Check::same('без права — пусто', McpTools::manifest(false), []);
$tools = McpTools::manifest(true);
Check::same('с правом статистики — оценки менеджеров, прежнее имя первым', array_column($tools, 'name'), ['toolsai_manager_scores', 'toolsai_manager_details']);
$t = $tools[0];
Check::same('метод нового модуля, вид read', [$t['method'], $t['kind']], ['shef.toolsaicrm.report.managerscores', 'read']);
Check::same('метод — вендор shef', explode('.', $t['method'])[0], 'shef');
Check::same('имя по правилам сервера', (bool)preg_match('/^[a-z0-9_]{2,48}$/', $t['name']), true);
Check::same('описание до 1000', mb_strlen($t['description']) <= 1000, true);
Check::same('схема до 8000', strlen((string)json_encode($t['input'], JSON_UNESCAPED_UNICODE)) <= 8000, true);
Check::same('поля схемы', array_keys($t['input']['properties']), ['from', 'to', 'userId', 'departmentId', 'limit']);
Check::same('в описании нет цен, названия модели и сравнений', preg_match('/DeepSeek|₽|руб|BitrixGPT/iu', json_encode($t, JSON_UNESCAPED_UNICODE)), 0);
Check::same('форма манифеста: name, title, description, method, kind, input', array_keys($t), ['name', 'title', 'description', 'method', 'kind', 'input']);

Check::group('регистрация');
$registered = Service::onRestServiceBuildDescription();
Check::same('область', array_keys($registered), ['shef_toolsaicrm']);
Check::same('методы', array_keys($registered['shef_toolsaicrm']), [McpTools::METHOD_MANIFEST, McpTools::METHOD_MANAGER_SCORES, McpTools::METHOD_RISK_DEALS, McpTools::METHOD_RECORD_ANALYSIS, McpTools::METHOD_ANALYZE_NOW, McpTools::METHOD_MARK_RECORD, McpTools::METHOD_ESCALATIONS, McpTools::METHOD_MANAGER_DETAILS]);
Check::same('имена методов', array_slice(array_keys($registered['shef_toolsaicrm']), 0, 2), ['shef.toolsaicrm.mcp.tools', 'shef.toolsaicrm.report.managerscores']);
foreach($registered['shef_toolsaicrm'] as $name => $cb)
{
	Check::same($name.' вызываем', is_callable($cb), true);
}

Check::group('аргументы');
[$args, $error] = McpTools::parse([], $now);
Check::same('по умолчанию: с 1-го по сегодня, лимит 30', [$args['period']->getFromValue(), $args['period']->getToValue(), $args['limit'], $args['userId'], $args['departmentId'], $error], ['2026-11-01', '2026-11-10', 30, 0, 0, null]);
[$args] = McpTools::parse(['from' => '2026-11-05', 'to' => '2026-11-03', 'userId' => '7', 'limit' => 999], $now);
Check::same('«с» позже «по» — меняем; id строкой; лимит до 50', [$args['period']->getFromValue(), $args['period']->getToValue(), $args['userId'], $args['limit']], ['2026-11-03', '2026-11-05', 7, 50]);
Check::same('плохая дата — ошибка, а не умолчание', McpTools::parse(['from' => '2026-02-30'], $now)[1][0], 'INVALID_ARGUMENT');
Check::same('мусор вместо даты', McpTools::parse(['to' => 'вчера'], $now)[1][0], 'INVALID_ARGUMENT');
Check::same('userId 0 — ошибка', McpTools::parse(['userId' => 0], $now)[1][0], 'INVALID_ARGUMENT');
Check::same('limit «abc» — ошибка', McpTools::parse(['limit' => 'abc'], $now)[1][0], 'INVALID_ARGUMENT');
Check::same('departmentId -1 — ошибка', McpTools::parse(['departmentId' => -1], $now)[1][0], 'INVALID_ARGUMENT');
Check::same('Period: один день', (static function() use($now): array
{
	$p = Period::fromRequest('2026-11-03', '2026-11-03', $now);

	return [$p->getFromValue(), $p->getToValue(), $p->till->format('Y-m-d')];
})(), ['2026-11-03', '2026-11-03', '2026-11-04']);

Check::group('рейтинг');
$scores = [
	['user' => 1, 'count' => 4, 'avg' => 70.5, 'min' => 40],
	['user' => 2, 'count' => 9, 'avg' => 88.0, 'min' => 60],
	['user' => 3, 'count' => 2, 'avg' => 70.5, 'min' => 55],
];
[$args] = McpTools::parse(['from' => '2026-11-01', 'to' => '2026-11-10'], $now);
$r = McpTools::managerScores($scores, $args, null, false, [1 => 'Иванов Пётр', 2 => 'Сидоров Олег'], '/u');
Check::same('лучшие первыми; при равном среднем — больше оценок', array_column($r['managers'], 'userId'), [2, 1, 3]);
Check::same('места', array_column($r['managers'], 'rank'), [1, 2, 3]);
Check::same('строка менеджера', $r['managers'][0], ['rank' => 1, 'userId' => 2, 'name' => 'Сидоров Олег', 'scores' => 9, 'avg' => 88.0, 'min' => 60]);
Check::same('имени нет — «#ID»', $r['managers'][2]['name'], '#3');
Check::same('период и ссылка', [$r['period'], $r['url']], [['from' => '2026-11-01', 'to' => '2026-11-10'], '/u']);
Check::same('полный список — без пометок', [isset($r['more']), isset($r['note']), isset($r['truncated'])], [false, false, false]);
$r = McpTools::managerScores($scores, ['limit' => 2] + $args, null, false, [], '/u');
Check::same('лимит — «more» с остатком', [count($r['managers']), $r['more']], [2, 1]);
$r = McpTools::managerScores($scores, $args, [1, 3], false, [], '/u');
Check::same('фильтр по отделу', array_column($r['managers'], 'userId'), [1, 3]);
$r = McpTools::managerScores($scores, ['userId' => 3] + $args, null, false, [], '/u');
Check::same('фильтр по сотруднику', array_column($r['managers'], 'userId'), [3]);
$r = McpTools::managerScores([], $args, null, false, [], '/u');
Check::same('пусто — пояснение', [$r['managers'], isset($r['note'])], [[], true]);
$r = McpTools::managerScores($scores, $args, null, true, [], '/u');
Check::same('усечено — пометка', [$r['truncated'], isset($r['note'])], [true, true]);
Check::same('имя в ответ модели: одна строка, без управляющих', McpTools::text("Иван\n\u{202E}Иванов\t"), 'Иван Иванов');
Check::same('отделы с подотделами', McpTools::expandDepartment(5, [5 => 1, 6 => 5, 7 => 6, 8 => 2]), [5, 6, 7]);
Check::same('отдел без детей', McpTools::expandDepartment(8, [5 => 1, 8 => 2]), [8]);
Check::same('ссылка на раздел отчёта с периодом', McpTools::url('https://p', $args), 'https://p/shef/toolsaicrm/?section=stats_managers&from=2026-11-01&to=2026-11-10');
Check::same('ссылка без внешнего адреса — от корня портала', str_starts_with(McpTools::url('', $args), '/shef/toolsaicrm/'), true);

Check::group('REST-методы');
RestAs::$all = true;
RestAs::$scores = $scores;
Check::same('манифест с правом', array_column(RestAs::tools([]), 'name'), ['toolsai_manager_scores', 'toolsai_manager_details']);
$r = $call('managerScores', ['from' => '2026-11-01', 'to' => '2026-11-10', 'limit' => 2]);
Check::same('ответ: места, имена, ссылка', [array_column($r['ok']['managers'], 'name'), $r['ok']['url'], $r['ok']['more']], [['Сидоров Олег', 'Иванов Пётр'], 'https://portal.example/shef/toolsaicrm/?section=stats_managers&from=2026-11-01&to=2026-11-10', 1]);
RestAs::$department = [3];
Check::same('отдел — фильтр', array_column($call('managerScores', ['departmentId' => 4])['ok']['managers'], 'userId'), [3]);
RestAs::$department = null;
$reads = RestAs::$reads;
Check::same('плохой аргумент — INVALID_ARGUMENT, БД не читается', [$call('managerScores', ['from' => 'x'])['error'] ?? '', RestAs::$reads], ['INVALID_ARGUMENT', $reads]);
Check::same('статус плохого аргумента — 400', $call('managerScores', ['limit' => 0])['status'] ?? '', CRestServer::STATUS_WRONG_REQUEST);

RestAs::$all = false;
Check::same('манифест без права — пусто', RestAs::tools([]), []);
$reads = RestAs::$reads;
$r = $call('managerScores', []);
Check::same('право — в самом методе, не только в манифесте', [$r['error'] ?? '', $r['status'] ?? '', RestAs::$reads], ['ACCESS_DENIED', CRestServer::STATUS_FORBIDDEN, $reads]);
// настоящее право: без сотрудника в токене AccessService не зовётся, ответ — нет права
\Bitrix\Main\Engine\CurrentUser::$id = null;
Check::same('токен без сотрудника — нет права', (new class extends Service { public static function ask(): bool { return static::canReportsAll(); } })::ask(), false);

Check::group('шесть инструментов: манифест');
$six = ['toolsai_risk_deals', 'toolsai_record_analysis', 'toolsai_escalations', 'toolsai_analyze_now', 'toolsai_mark_record', 'toolsai_manager_scores', 'toolsai_manager_details'];
$full = McpTools::manifest(true, true, true);
Check::same('все права — шесть новых и прежний', array_column($full, 'name'), $six);
Check::same('только просмотр — записи, дела, отметка', array_column(McpTools::manifest(false, true, false), 'name'), ['toolsai_risk_deals', 'toolsai_record_analysis', 'toolsai_escalations', 'toolsai_mark_record']);
Check::same('только запуск — оценить сейчас', array_column(McpTools::manifest(false, false, true), 'name'), ['toolsai_analyze_now']);
Check::same('без прав — пусто', McpTools::manifest(false, false, false), []);
$kinds = array_column($full, 'kind', 'name');
Check::same('запись — только оценить и отметка', array_keys(array_filter($kinds, static fn(string $k): bool => $k === 'write')), ['toolsai_analyze_now', 'toolsai_mark_record']);
foreach($full as $tool)
{
	$n = $tool['name'];
	Check::same($n.': имя, вендор, описание и схема по правилам сервера', [
		(bool)preg_match('/^[a-z0-9_]{2,48}$/', $n),
		explode('.', $tool['method'])[0],
		mb_strlen($tool['description']) >= 20 && mb_strlen($tool['description']) <= 1000,
		strlen((string)json_encode($tool['input'], JSON_UNESCAPED_UNICODE)) <= 8000,
		str_contains(json_encode($tool['input']), '$ref'),
	], [true, 'shef', true, true, false]);
	Check::same($n.': нет цен, названия модели, сравнений, параметров «кто я»', [
		preg_match('/DeepSeek|₽|руб|BitrixGPT|Битрикс24/iu', json_encode($tool, JSON_UNESCAPED_UNICODE)),
		preg_match('/"(auth|member_id|portal|domain|token|asUser|runAs)"/i', json_encode($tool['input'])),
	], [0, 0]);
	Check::same($n.': метод зарегистрирован', isset(Service::onRestServiceBuildDescription()['shef_toolsaicrm'][$tool['method']]), true);
}
$byName = array_column($full, null, 'name');
Check::same('risk_deals: minRisk обязателен, лимит до 50', [$byName['toolsai_risk_deals']['input']['required'], $byName['toolsai_risk_deals']['input']['properties']['limit']['maximum']], [['minRisk'], 50]);
Check::same('analyze_now: requestId обязателен', $byName['toolsai_analyze_now']['input']['required'], ['entityTypeId', 'id', 'requestId']);
Check::same('mark_record: у старшего reason обязателен', $byName['toolsai_mark_record']['input']['allOf'][0]['then']['required'], ['reason']);
Check::same('manager_details: период и менеджер обязательны', $byName['toolsai_manager_details']['input']['required'], ['userId', 'from', 'to']);
Check::same('цели совпадают с проектом контрактов: имена и методы', array_map(static fn(array $t): string => $t['name'].'='.$t['method'], array_slice($full, 0, 5)), [
	'toolsai_risk_deals=shef.toolsaicrm.riskdeals', 'toolsai_record_analysis=shef.toolsaicrm.recordanalysis', 'toolsai_escalations=shef.toolsaicrm.escalations',
	'toolsai_analyze_now=shef.toolsaicrm.analyzenow', 'toolsai_mark_record=shef.toolsaicrm.markrecord',
]);

Check::group('шесть инструментов: аргументы');
Check::same('риск: порог обязателен', McpQuery::riskDeals([])[1][0], 'INVALID_ARGUMENT');
Check::same('риск: порог 101 — ошибка', McpQuery::riskDeals(['minRisk' => 101])[1][0], 'INVALID_ARGUMENT');
Check::same('риск: порог «x» — ошибка', McpQuery::riskDeals(['minRisk' => 'x'])[1][0], 'INVALID_ARGUMENT');
Check::same('риск: умолчания', McpQuery::riskDeals(['minRisk' => '70'])[0], ['minRisk' => 70, 'categoryId' => -1, 'managerId' => 0, 'offset' => 0, 'limit' => 20]);
Check::same('риск: воронка 0 допустима, менеджер 0 — нет', [McpQuery::riskDeals(['minRisk' => 1, 'categoryId' => 0])[0]['categoryId'], McpQuery::riskDeals(['minRisk' => 1, 'managerId' => 0])[1][0] ?? 'ok'], [0, 'INVALID_ARGUMENT']);
Check::same('риск: limit 51 и offset -1 — ошибка', [McpQuery::riskDeals(['minRisk' => 1, 'limit' => 51])[1][0], McpQuery::riskDeals(['minRisk' => 1, 'offset' => -1])[1][0]], ['INVALID_ARGUMENT', 'INVALID_ARGUMENT']);
Check::same('риск: массив вместо числа — ошибка', McpQuery::riskDeals(['minRisk' => [50]])[1][0], 'INVALID_ARGUMENT');
Check::same('запись: тип и ID обязательны', [McpQuery::recordAnalysis([])[1][0], McpQuery::recordAnalysis(['entityTypeId' => 2])[1][0], McpQuery::recordAnalysis(['entityTypeId' => 2, 'id' => 5])[1]], ['INVALID_ARGUMENT', 'INVALID_ARGUMENT', null]);
Check::same('запись: ID «5 OR 1=1» — ошибка', McpQuery::recordAnalysis(['entityTypeId' => 2, 'id' => '5 OR 1=1'])[1][0], 'INVALID_ARGUMENT');
Check::same('оценить: requestId обязателен, до 64, без управляющих', [
	McpQuery::analyzeNow(['entityTypeId' => 2, 'id' => 5])[1][0],
	McpQuery::analyzeNow(['entityTypeId' => 2, 'id' => 5, 'requestId' => str_repeat('a', 65)])[1][0],
	McpQuery::analyzeNow(['entityTypeId' => 2, 'id' => 5, 'requestId' => "a\nb"])[1][0],
	McpQuery::analyzeNow(['entityTypeId' => 2, 'id' => 5, 'requestId' => ' r1 '])[0]['requestId'],
], ['INVALID_ARGUMENT', 'INVALID_ARGUMENT', 'INVALID_ARGUMENT', 'r1']);
Check::same('отметка: роль только manager и senior', [McpQuery::markRecord(['entityTypeId' => 2, 'id' => 5, 'role' => 'admin'])[1][0], McpQuery::markRecord(['entityTypeId' => 2, 'id' => 5])[1][0], McpQuery::markRecord(['entityTypeId' => 2, 'id' => 5, 'role' => 'manager'])[1]], ['INVALID_ARGUMENT', 'INVALID_ARGUMENT', null]);
Check::same('отметка: пояснение обрезается по краям, длиннее 1000 — ошибка', [McpQuery::markRecord(['entityTypeId' => 2, 'id' => 5, 'role' => 'senior', 'reason' => '  Клиент подтвердил оплату  '])[0]['reason'], McpQuery::markRecord(['entityTypeId' => 2, 'id' => 5, 'role' => 'senior', 'reason' => str_repeat('я', 1001)])[1][0]], ['Клиент подтвердил оплату', 'INVALID_ARGUMENT']);
Check::same('дела: overdueOnly — только булево', [McpQuery::escalations(['overdueOnly' => 'yes'])[1][0], McpQuery::escalations(['overdueOnly' => true])[0]['overdueOnly'], McpQuery::escalations([])[0]['overdueOnly']], ['INVALID_ARGUMENT', true, false]);
Check::same('менеджер: userId, from, to обязательны; дата настоящая', [
	McpQuery::managerDetails(['from' => '2026-11-01', 'to' => '2026-11-05'])[1][0],
	McpQuery::managerDetails(['userId' => 3, 'to' => '2026-11-05'])[1][0],
	McpQuery::managerDetails(['userId' => 3, 'from' => '2026-02-30', 'to' => '2026-11-05'])[1][0],
	McpQuery::managerDetails(['userId' => 3, 'from' => '2026-11-01', 'to' => '2026-11-05'])[1],
], ['INVALID_ARGUMENT', 'INVALID_ARGUMENT', 'INVALID_ARGUMENT', null]);

Check::group('шесть инструментов: страницы и сроки');
$rows = array_map(static fn(int $i): array => ['n' => $i], range(1, 7));
$p = McpQuery::page($rows, 0, 3);
Check::same('первая страница: next и total', [count($p['items']), $p['next'], $p['total']], [3, 3, 7]);
$p = McpQuery::page($rows, 6, 3);
Check::same('последняя: next — null', [count($p['items']), $p['next']], [1, null]);
$p = McpQuery::page($rows, 20, 3);
Check::same('за краем: пусто, next — null', [$p['items'], $p['next'], $p['total']], [[], null, 7]);
$big = array_map(static fn(int $i): array => ['t' => str_repeat('я', 3000)], range(1, 50));
$p = McpQuery::page($big, 0, 50);
Check::same('большой ответ сокращается с пометкой, next ведёт к остатку', [$p['truncated'] ?? false, count($p['items']) < 50, $p['next'] === count($p['items'])], [true, true, true]);
$d = McpQuery::deadline(1000000, false, 1000000 + 24 * 3600 + 1);
Check::same('срок — сутки, просрочено, пока не отмечено', [$d['deadline'], $d['state'], $d['overdue']], [1086400, 'open', true]);
Check::same('отмечено — не просрочено', McpQuery::deadline(1000000, true, 9999999)['overdue'], false);
Check::same('до срока — не просрочено', McpQuery::deadline(1000000, false, 1000100)['overdue'], false);
Check::same('сводка оценок', [McpQuery::summary([60, 80, 100]), McpQuery::summary([])], [['count' => 3, 'avg' => 80.0, 'min' => 60, 'max' => 100], ['count' => 0]]);
Check::same('оценка из истории: баллы и разбор; мусор и вне 0–100 — нет', [
	McpQuery::score('{"managerScore":72,"managerReview":"Звонок ‮хороший"}'),
	McpQuery::score('{"managerScore":101}'), McpQuery::score('{"managerScore":"72"}'), McpQuery::score('не json'), McpQuery::score(null),
], [['score' => 72, 'review' => 'Звонок хороший'], null, null, null, null]);

// Общая обстановка: сотрудник 7 видит сделки 11, 12 и лид 21; право менять — только сделка 11
RestAs::$user = 7;
RestAs::$actions = ['view.use' => true, 'view.run' => true];
RestAs::$records = [
	'2:11' => ['title' => 'Сделка А', 'assigned' => 7, 'ack' => null, 'canUpdate' => true],
	'2:12' => ['title' => "Сделка Б\n\u{202E}", 'assigned' => 8, 'ack' => '9|1800000000', 'canUpdate' => false],
	'1:21' => ['title' => 'Лид В', 'assigned' => 7, 'ack' => null, 'canUpdate' => false],
];
$ts = 1800000000;

Check::group('toolsai_risk_deals');
RestAs::$risk = [
	['ENTITY_ID' => 13, 'RISK' => 95, 'WHY' => 'чужая сделка', 'NEXT_STEP' => 'x', 'CHECKED_AT' => $ts, 'ASSIGNED' => 9],
	['ENTITY_ID' => 11, 'RISK' => 80, 'WHY' => 'нет дел', 'NEXT_STEP' => 'позвонить', 'CHECKED_AT' => $ts, 'ASSIGNED' => 7],
	['ENTITY_ID' => 12, 'RISK' => 60, 'WHY' => 'тишина', 'NEXT_STEP' => 'написать', 'CHECKED_AT' => $ts, 'ASSIGNED' => 8],
];
$r = $call('riskDeals', ['minRisk' => 50]);
Check::same('чужая сделка не попадает ни в список, ни в total', [array_column($r['ok']['items'], 'id'), $r['ok']['total'], $r['ok']['next']], [[11, 12], 2, null]);
Check::same('строка: риск, причина, действие, ссылка, название очищено', [$r['ok']['items'][0]['risk'], $r['ok']['items'][0]['why'], $r['ok']['items'][0]['nextStep'], $r['ok']['items'][0]['url'], $r['ok']['items'][1]['title']], [80, 'нет дел', 'позвонить', 'https://portal.example/crm/2/11/', 'Сделка Б']);
$r = $call('riskDeals', ['minRisk' => 50, 'limit' => 1]);
Check::same('страница: next считается по доступным', [count($r['ok']['items']), $r['ok']['next'], $r['ok']['total']], [1, 1, 2]);
$r = $call('riskDeals', ['minRisk' => 50, 'limit' => 1, 'offset' => 1]);
Check::same('вторая страница', [array_column($r['ok']['items'], 'id'), $r['ok']['next']], [[12], null]);
Check::same('порог и менеджер сужают', array_column($call('riskDeals', ['minRisk' => 70, 'managerId' => 7])['ok']['items'], 'id'), [11]);
Check::same('плохой порог — INVALID_ARGUMENT, 400', [$call('riskDeals', [])['error'], $call('riskDeals', ['minRisk' => 500])['status']], ['INVALID_ARGUMENT', CRestServer::STATUS_WRONG_REQUEST]);
RestAs::$actions = [];
Check::same('без права «Вид AI» — отказ в самом методе', [$call('riskDeals', ['minRisk' => 1])['error'], $call('riskDeals', ['minRisk' => 1])['status']], ['ACCESS_DENIED', CRestServer::STATUS_FORBIDDEN]);
RestAs::$actions = ['view.use' => true, 'view.run' => true];
RestAs::$user = 0;
Check::same('без сотрудника в токене — отказ', $call('riskDeals', ['minRisk' => 1])['error'], 'ACCESS_DENIED');
RestAs::$user = 7;

Check::group('toolsai_record_analysis');
RestAs::$verdict = ['at' => $ts, 'risk' => 80, 'why' => 'нет дел', 'nextStep' => 'позвонить'];
RestAs::$history = [
	['at' => $ts, 'risk' => 80, 'why' => 'нет дел', 'action' => 'дело менеджеру', 'marked' => false],
	['at' => $ts - 86400, 'risk' => 40, 'why' => 'ок', 'action' => 'ничего', 'marked' => true],
];
$r = $call('recordAnalysis', ['entityTypeId' => 2, 'id' => 11]);
Check::same('вердикт, история, ссылка', [$r['ok']['latest']['risk'], $r['ok']['latest']['nextStep'], count($r['ok']['items']), $r['ok']['total'], $r['ok']['record']['url'], $r['ok']['record']['title']], [80, 'позвонить', 2, 2, 'https://portal.example/crm/2/11/', 'Сделка А']);
Check::same('история постранично', [array_column($call('recordAnalysis', ['entityTypeId' => 2, 'id' => 11, 'limit' => 1])['ok']['items'], 'risk'), $call('recordAnalysis', ['entityTypeId' => 2, 'id' => 11, 'limit' => 1])['ok']['next']], [[80], 1]);
$denied = $call('recordAnalysis', ['entityTypeId' => 2, 'id' => 999]);
$other = $call('recordAnalysis', ['entityTypeId' => 2, 'id' => 13]);
Check::same('недоступная и отсутствующая — один и тот же ответ', [$denied, $other === $denied], [['error' => 'ACCESS_DENIED', 'message' => 'Запись недоступна или не найдена', 'status' => CRestServer::STATUS_FORBIDDEN], true]);
Check::same('тип без анализа — INVALID_ARGUMENT', $call('recordAnalysis', ['entityTypeId' => 3, 'id' => 1])['error'], 'INVALID_ARGUMENT');
RestAs::$verdict = null;
Check::same('проверок не было — latest пуст', $call('recordAnalysis', ['entityTypeId' => 2, 'id' => 11])['ok']['latest'], null);
RestAs::$actions = [];
Check::same('без права — отказ', $call('recordAnalysis', ['entityTypeId' => 2, 'id' => 11])['error'], 'ACCESS_DENIED');
RestAs::$actions = ['view.use' => true, 'view.run' => true];

Check::group('toolsai_analyze_now');
RestAs::$verdict = ['at' => $ts - 100, 'risk' => 40, 'why' => 'старое', 'nextStep' => 'a'];
RestAs::$runs = 0;
$q = ['entityTypeId' => 2, 'id' => 11, 'requestId' => 'req-1'];
$r = $call('analyzeNow', $q);
Check::same('запуск: статус, прежний и новый вердикт, расход одного запуска', [$r['ok']['status'], $r['ok']['before']['risk'], $r['ok']['after']['risk'], RestAs::$runs, isset($r['ok']['replayed'])], ['done', 40, 40, 1, false]);
$r = $call('analyzeNow', $q);
Check::same('повтор с тем же requestId — без нового запуска, replayed', [$r['ok']['replayed'] ?? false, RestAs::$runs], [true, 1]);
Check::same('другая запись без права менять — отказ', $call('analyzeNow', ['id' => 12] + $q)['error'] ?? '', 'ACCESS_DENIED');
RestAs::$records['2:12']['canUpdate'] = true;
Check::same('тот же requestId для другой записи (доступной) — INVALID_ARGUMENT, запуска нет', [$call('analyzeNow', ['id' => 12] + $q)['error'] ?? '', RestAs::$runs], ['INVALID_ARGUMENT', 1]);
RestAs::$records['2:12']['canUpdate'] = false;
Check::same('новый requestId — новый запуск', [$call('analyzeNow', ['requestId' => 'req-2'] + $q)['ok']['status'], RestAs::$runs], ['done', 2]);
RestAs::$records['2:11']['canUpdate'] = false;
Check::same('при повторе права проверяются заново', [$call('analyzeNow', $q)['error'], RestAs::$runs], ['ACCESS_DENIED', 2]);
RestAs::$records['2:11']['canUpdate'] = true;
$before = RestAs::$runs;
Check::same('нет права менять запись — отказ, запуска нет', [$call('analyzeNow', ['id' => 21, 'entityTypeId' => 1, 'requestId' => 'r3'])['error'], RestAs::$runs], ['ACCESS_DENIED', $before]);
RestAs::$actions = ['view.use' => true];
Check::same('нет права запускать — отказ, запуска нет', [$call('analyzeNow', ['requestId' => 'r4'] + $q)['error'], RestAs::$runs], ['ACCESS_DENIED', $before]);
RestAs::$actions = ['view.use' => true, 'view.run' => true];
RestAs::$run = ['status' => 'off', 'reason' => 'quota', 'message' => 'Месячная квота AI исчерпана'];
$r = $call('analyzeNow', ['requestId' => 'r5'] + $q);
Check::same('квота исчерпана — QUOTA_EXCEEDED, результат не запоминается', [$r['error'], $r['status'], isset(RestAs::$idem[hash('sha256', "7\nshef.toolsaicrm.analyzenow\nr5")])], ['QUOTA_EXCEEDED', CRestServer::STATUS_FORBIDDEN, false]);
RestAs::$run = ['status' => 'off', 'reason' => 'noProfile', 'message' => 'Нет включённого профиля'];
$r = $call('analyzeNow', ['requestId' => 'r6'] + $q);
Check::same('нет профиля — ответ со статусом и причиной, не запоминается', [$r['ok']['status'], $r['ok']['reason'], isset(RestAs::$idem[hash('sha256', "7\nshef.toolsaicrm.analyzenow\nr6")])], ['off', 'noProfile', false]);
RestAs::$busy = true;
Check::same('тот же запрос уже выполняется — REQUEST_IN_PROGRESS', $call('analyzeNow', ['requestId' => 'r7'] + $q)['error'], 'REQUEST_IN_PROGRESS');
RestAs::$busy = false;
RestAs::$run = ['status' => 'done', 'reason' => '', 'message' => 'Риск 80%.'];

Check::group('toolsai_mark_record');
RestAs::$mark = null;
RestAs::$marks = 0;
$r = $call('markRecord', ['entityTypeId' => 2, 'id' => 11, 'role' => 'manager']);
Check::same('менеджер: отметка поставлена, было — пусто', [$r['ok']['status'], $r['ok']['previous'], $r['ok']['current']['userId'], RestAs::$marks, RestAs::$lastMarkArgs], ['marked', null, 7, 1, [11, 'manager', 7, '']]);
Check::same('старший без пояснения или с коротким — INVALID_ARGUMENT, записи нет', [$call('markRecord', ['entityTypeId' => 2, 'id' => 11, 'role' => 'senior'])['error'], $call('markRecord', ['entityTypeId' => 2, 'id' => 11, 'role' => 'senior', 'reason' => 'коротко'])['error'], RestAs::$marks], ['INVALID_ARGUMENT', 'INVALID_ARGUMENT', 1]);
$r = $call('markRecord', ['entityTypeId' => 2, 'id' => 11, 'role' => 'senior', 'reason' => '  Клиент подтвердил оплату, риск снят  ']);
Check::same('старший с пояснением — отметка, пояснение без крайних пробелов уходит в запись', [$r['ok']['status'], RestAs::$lastMarkArgs[3]], ['marked', 'Клиент подтвердил оплату, риск снят']);
RestAs::$markResult = ['error' => 'Отметку ставит только ответственный', 'code' => 'forbidden', 'value' => null];
Check::same('не адресат — ACCESS_DENIED', $call('markRecord', ['entityTypeId' => 2, 'id' => 11, 'role' => 'manager'])['error'], 'ACCESS_DENIED');
RestAs::$markResult = ['error' => 'Не удалось записать отметку', 'code' => 'write', 'value' => null];
Check::same('сбой записи — MARK_FAILED, 500', [$call('markRecord', ['entityTypeId' => 2, 'id' => 11, 'role' => 'manager'])['error'], $call('markRecord', ['entityTypeId' => 2, 'id' => 11, 'role' => 'manager'])['status']], ['MARK_FAILED', CRestServer::STATUS_INTERNAL]);
RestAs::$markResult = ['error' => null, 'code' => '', 'value' => '7|1800000000'];
RestAs::$mark = '9|1799990000';
$marks = RestAs::$marks;
$r = $call('markRecord', ['entityTypeId' => 2, 'id' => 11, 'role' => 'manager']);
Check::same('уже отмечено — ничего не пишем, прежняя отметка в ответе', [$r['ok']['status'], $r['ok']['previous']['userId'], $r['ok']['current'] === $r['ok']['previous'], RestAs::$marks], ['already', 9, true, $marks]);
RestAs::$mark = null;
$marks = RestAs::$marks;
Check::same('нет права менять запись — отказ до записи', [$call('markRecord', ['entityTypeId' => 2, 'id' => 12, 'role' => 'manager'])['error'], RestAs::$marks], ['ACCESS_DENIED', $marks]);
Check::same('несуществующая запись — тот же отказ', $call('markRecord', ['entityTypeId' => 2, 'id' => 999, 'role' => 'manager'])['message'], 'Запись недоступна или не найдена');
RestAs::$actions = [];
Check::same('без права «Вид AI» — отказ', [$call('markRecord', ['entityTypeId' => 2, 'id' => 11, 'role' => 'manager'])['error'], RestAs::$marks], ['ACCESS_DENIED', $marks]);
RestAs::$actions = ['view.use' => true, 'view.run' => true];

Check::group('toolsai_escalations');
$now = time();
RestAs::$escalated = [
	['ENTITY_TYPE_ID' => 2, 'ENTITY_ID' => 11, 'RISK' => 85, 'WHY' => 'нет дел', 'ESCALATED_AT' => $now - 3 * 86400],
	['ENTITY_TYPE_ID' => 2, 'ENTITY_ID' => 12, 'RISK' => 70, 'WHY' => 'отмечено', 'ESCALATED_AT' => $now - 2 * 86400],
	['ENTITY_TYPE_ID' => 1, 'ENTITY_ID' => 21, 'RISK' => 90, 'WHY' => 'свежее', 'ESCALATED_AT' => $now - 3600],
	['ENTITY_TYPE_ID' => 2, 'ENTITY_ID' => 13, 'RISK' => 99, 'WHY' => 'чужое', 'ESCALATED_AT' => $now - 3600],
	['ENTITY_TYPE_ID' => 3, 'ENTITY_ID' => 1, 'RISK' => 99, 'WHY' => 'не наш тип', 'ESCALATED_AT' => $now - 3600],
];
$r = $call('escalations', []);
Check::same('чужие записи и чужие типы не видны, total — по доступным', [array_column($r['ok']['items'], 'id'), $r['ok']['total']], [[11, 12, 21], 3]);
$byId = array_column($r['ok']['items'], null, 'id');
Check::same('состояние и просрочка: открыто и давно — просрочено; отмечено — done; свежее — в срок', [
	[$byId[11]['state'], $byId[11]['overdue']], [$byId[12]['state'], $byId[12]['overdue']], [$byId[21]['state'], $byId[21]['overdue']],
], [['open', true], ['done', false], ['open', false]]);
Check::same('в строке — ссылка и срок', [$byId[11]['url'], is_string($byId[11]['deadline']), $byId[21]['entityTypeId']], ['https://portal.example/crm/2/11/', true, 1]);
$r = $call('escalations', ['overdueOnly' => true]);
Check::same('только просроченные', [array_column($r['ok']['items'], 'id'), $r['ok']['total']], [[11], 1]);
$r = $call('escalations', ['limit' => 2]);
Check::same('страница', [count($r['ok']['items']), $r['ok']['next'], $r['ok']['total']], [2, 2, 3]);
Check::same('overdueOnly не булево — INVALID_ARGUMENT', $call('escalations', ['overdueOnly' => 'да'])['error'], 'INVALID_ARGUMENT');
RestAs::$actions = [];
Check::same('без права — отказ', $call('escalations', [])['error'], 'ACCESS_DENIED');
RestAs::$actions = ['view.use' => true, 'view.run' => true];

Check::group('toolsai_manager_details');
RestAs::$all = true;
RestAs::$managerRows = [
	['ENTITY_TYPE_ID' => 2, 'ENTITY_ID' => 11, 'AT' => $ts, 'EXTRA' => '{"managerScore":80,"managerReview":"Хорошо\nзвонил"}'],
	['ENTITY_TYPE_ID' => 2, 'ENTITY_ID' => 13, 'AT' => $ts - 100, 'EXTRA' => '{"managerScore":10,"managerReview":"чужая запись"}'],
	['ENTITY_TYPE_ID' => 1, 'ENTITY_ID' => 21, 'AT' => $ts - 200, 'EXTRA' => '{"managerScore":60}'],
	['ENTITY_TYPE_ID' => 2, 'ENTITY_ID' => 12, 'AT' => $ts - 300, 'EXTRA' => '{"risk":1}'],
];
$q = ['userId' => 7, 'from' => '2026-11-01', 'to' => '2026-11-30'];
$r = $call('managerDetails', $q);
Check::same('строки только по читаемым записям; сводка — только по ним', [array_column($r['ok']['items'], 'id'), $r['ok']['summary'], $r['ok']['total']], [[11, 21], ['count' => 2, 'avg' => 70.0, 'min' => 60, 'max' => 80], 2]);
Check::same('строка: дата, балл, ссылка, разбор одной строкой', [$r['ok']['items'][0]['score'], $r['ok']['items'][0]['url'], $r['ok']['items'][0]['review'], is_string($r['ok']['items'][0]['at'])], [80, 'https://portal.example/crm/2/11/', 'Хорошо звонил', true]);
Check::same('период и менеджер в ответе', [$r['ok']['period'], $r['ok']['manager']['userId']], [['from' => '2026-11-01', 'to' => '2026-11-30'], 7]);
Check::same('страница', [count($call('managerDetails', $q + ['limit' => 1])['ok']['items']), $call('managerDetails', $q + ['limit' => 1])['ok']['next']], [1, 1]);
Check::same('период обязателен', $call('managerDetails', ['userId' => 7])['error'], 'INVALID_ARGUMENT');
RestAs::$all = false;
Check::same('без права «Статистика по всему порталу» — отказ в самом методе, даже с правом на записи', [$call('managerDetails', $q)['error'], $call('managerDetails', $q)['status']], ['ACCESS_DENIED', CRestServer::STATUS_FORBIDDEN]);
RestAs::$all = true;
RestAs::$managerRows = [];
Check::same('оценок нет — пустая сводка', [$call('managerDetails', $q)['ok']['items'], $call('managerDetails', $q)['ok']['summary']], [[], ['count' => 0]]);

Check::group('шесть инструментов: манифест по правам сотрудника');
RestAs::$all = true;
RestAs::$actions = ['view.use' => true, 'view.run' => true];
Check::same('все права — семь инструментов', array_column(RestAs::tools([]), 'name'), $six);
RestAs::$all = false;
RestAs::$actions = ['view.use' => true];
Check::same('только просмотр', array_column(RestAs::tools([]), 'name'), ['toolsai_risk_deals', 'toolsai_record_analysis', 'toolsai_escalations', 'toolsai_mark_record']);
RestAs::$actions = [];
Check::same('нет прав — пусто', RestAs::tools([]), []);

Check::group('просмотр части данных, строки и устойчивость');
RestAs::$all = true;
RestAs::$actions = ['view.use' => true, 'view.run' => true];
RestAs::$risk = array_map(static fn(int $i): array => ['ENTITY_ID' => 100000 + $i, 'RISK' => 99, 'WHY' => '', 'NEXT_STEP' => '', 'CHECKED_AT' => 0, 'ASSIGNED' => 9], range(1, Service::SCAN_MAX));
$r = $call('riskDeals', ['minRisk' => 1]);
Check::same('просмотрено SCAN_MAX чужих строк — пусто, но с пометкой «неполно»', [$r['ok']['items'], $r['ok']['total'], $r['ok']['partial'] ?? false, isset($r['ok']['note'])], [[], 0, true, true]);
RestAs::$risk = [['ENTITY_ID' => 13, 'RISK' => 95, 'WHY' => '', 'NEXT_STEP' => '', 'CHECKED_AT' => 0, 'ASSIGNED' => 9]];
$r = $call('riskDeals', ['minRisk' => 1]);
Check::same('одна чужая строка: ни в списке, ни в total, без пометки', [$r['ok']['items'], $r['ok']['total'], isset($r['ok']['partial'])], [[], 0, false]);
RestAs::$escalated = array_map(static fn(int $i): array => ['ENTITY_TYPE_ID' => 3, 'ENTITY_ID' => $i, 'RISK' => 1, 'WHY' => '', 'ESCALATED_AT' => 1], range(1, Service::SCAN_MAX));
Check::same('дела: упор в предел по сырым строкам (чужой тип отсеян) — «неполно»', $call('escalations', [])['ok']['partial'] ?? false, true);
RestAs::$managerRows = array_map(static fn(int $i): array => ['ENTITY_TYPE_ID' => 2, 'ENTITY_ID' => $i, 'AT' => 1, 'EXTRA' => '{}'], range(1, Service::SCAN_MAX));
Check::same('оценки: упор в предел по сырым строкам (без оценки) — «неполно»', $call('managerDetails', ['userId' => 7, 'from' => '2026-11-01', 'to' => '2026-11-30'])['ok']['partial'] ?? false, true);
RestAs::$managerRows = [];
Check::same('overdueOnly строкой: true/Y/1 и false/N/0 принимаются, мусор — ошибка', [
	McpQuery::escalations(['overdueOnly' => 'true'])[0]['overdueOnly'], McpQuery::escalations(['overdueOnly' => 'Y'])[0]['overdueOnly'], McpQuery::escalations(['overdueOnly' => '1'])[0]['overdueOnly'],
	McpQuery::escalations(['overdueOnly' => 'false'])[0]['overdueOnly'], McpQuery::escalations(['overdueOnly' => 'N'])[0]['overdueOnly'], McpQuery::escalations(['overdueOnly' => 'maybe'])[1][0],
], [true, true, true, false, false, 'INVALID_ARGUMENT']);
$huge = McpQuery::pageOf([['t' => str_repeat('я', McpQuery::RESPONSE_MAX)], ['t' => 'x']], 0, 5);
Check::same('одна строка больше предела — next идёт дальше, а не зацикливается', [$huge['items'], $huge['truncated'], $huge['next']], [[], true, 1]);
Check::same('просрочка: ровно в срок — ещё не просрочено', McpQuery::deadline(1000, false, 1000 + 24 * 3600)['overdue'], false);
RestAs::$records['2:11']['canUpdate'] = true;
RestAs::$run = ['status' => 'error', 'reason' => '', 'message' => 'Ошибка анализа: SQLSTATE[42S02] таблица secret_table'];
$r = $call('analyzeNow', ['entityTypeId' => 2, 'id' => 11, 'requestId' => 'err-1']);
Check::same('сбой анализа: сырой текст не уходит модели, не запоминается', [$r['ok']['status'], str_contains($r['ok']['message'], 'SQLSTATE'), isset(RestAs::$idem[hash('sha256', "7\nshef.toolsaicrm.analyzenow\nerr-1")])], ['error', false, false]);
RestAs::$run = ['status' => 'skipped', 'reason' => '', 'message' => 'Анализ пропущен'];
$runs = RestAs::$runs;
$call('analyzeNow', ['entityTypeId' => 2, 'id' => 11, 'requestId' => 'skip-1']);
$call('analyzeNow', ['entityTypeId' => 2, 'id' => 11, 'requestId' => 'skip-1']);
Check::same('пропуск запоминается: повтор без нового запуска', RestAs::$runs, $runs + 1);

$sql = \Shef\ToolsAiCrm\Stats\ManagerScores::detailsSql([2 => 'b_crm_deal'], '`h_tbl`', "'2026-11-01'", "'2026-12-01'", 7, 50);
Check::same('SQL оценок менеджера: запись, период, ответственный, порядок, предел', [
	str_contains($sql, 'h.ENTITY_TYPE_ID, h.ENTITY_ID, h.CREATED_AT, h.EXTRA'), str_contains($sql, "h.CREATED_AT >= '2026-11-01' AND h.CREATED_AT < '2026-12-01'"),
	str_contains($sql, 'COALESCE(o2.ASSIGNED_BY_ID, 0) = 7'), str_contains($sql, 'ORDER BY h.CREATED_AT DESC, h.ID DESC'), str_ends_with($sql, 'LIMIT 50'),
], [true, true, true, true, true]);
Check::same('SQL: нулевой менеджер и предел поднимаются до 1 — не «все»', [str_contains(\Shef\ToolsAiCrm\Stats\ManagerScores::detailsSql([2 => 'b_crm_deal'], 'h', 'a', 'b', 0, 0), '= 1'), str_ends_with(\Shef\ToolsAiCrm\Stats\ManagerScores::detailsSql([2 => 'b_crm_deal'], 'h', 'a', 'b', 0, 0), 'LIMIT 1')], [true, true]);

Check::finish();
}
