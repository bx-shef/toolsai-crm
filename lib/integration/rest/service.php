<?php declare(strict_types=1);

namespace Shef\ToolsAiCrm\Integration\Rest;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\UserTable;
use Bitrix\Rest\RestException;
use Shef\ToolsAiCrm\Analysis\Model\EntityCheckTable;
use Shef\ToolsAiCrm\Analysis\Model\HistoryTable;
use Shef\ToolsAiCrm\Analysis\EntityType;
use Shef\ToolsAiCrm\Analysis\EntityTypes;
use Shef\ToolsAiCrm\Analysis\LastChecks;
use Shef\ToolsAiCrm\Container;
use Shef\ToolsAiCrm\Deal\Field\AckMark;
use Shef\ToolsAiCrm\Deal\Field\AckValue;
use Shef\ToolsAiCrm\Main\Constants;
use Shef\ToolsAiCrm\Rest\McpQuery;
use Shef\ToolsAiCrm\Rest\Period;
use Shef\Options\Main\TempFile\Pid;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Shef\ToolsAiCrm\Deal\Model\DealProfileTable;
use Shef\ToolsAiCrm\Rest\McpTools;
use Shef\ToolsAiCrm\Stats\AnalysisOwners;
use Shef\ToolsAiCrm\Stats\ManagerScores;

/**
 * REST-методы авто-анализа CRM для MCP-сервера toolsai-mcp — область
 * shef_toolsaicrm, подписка rest:OnRestServiceBuildDescription (installEvents).
 * Что отдаёт манифест и как разбираются аргументы — Rest\McpTools.
 *
 * Вызов идёт токеном сотрудника: право «Статистика по всему порталу»
 * (reports.all, роли shef.toolsai — публичный AccessService) проверяется для
 * него самого в каждом методе, не только в манифесте: манифест кешируется
 * сервером на 5 минут. Сотрудник — только из токена (CurrentUser), параметра
 * «кто» нет.
 *
 * Ошибки — RestException с кодом и понятным текстом.
 */
class Service
{
	public const HISTORY_LIMIT = 20000;
	/** Действие ролей shef.toolsai, открывающее отчёт «Оценка работы менеджеров». */
	public const ACTION_REPORTS_ALL = 'reports.all';

	/** Обработчик rest:OnRestServiceBuildDescription. */
	public static function onRestServiceBuildDescription(): array
	{
		return [
			McpTools::SCOPE => [
				McpTools::METHOD_MANIFEST => [static::class, 'tools'],
				McpTools::METHOD_MANAGER_SCORES => [static::class, 'managerScores'],
				McpTools::METHOD_RISK_DEALS => [static::class, 'riskDeals'],
				McpTools::METHOD_RECORD_ANALYSIS => [static::class, 'recordAnalysis'],
				McpTools::METHOD_ANALYZE_NOW => [static::class, 'analyzeNow'],
				McpTools::METHOD_MARK_RECORD => [static::class, 'markRecord'],
				McpTools::METHOD_ESCALATIONS => [static::class, 'escalations'],
				McpTools::METHOD_MANAGER_DETAILS => [static::class, 'managerDetails'],
			],
		];
	}

	/** Манифест инструментов для toolsai-mcp: только то, что открыто сотруднику из токена. */
	public static function tools(array $query, $nav = null, $server = null): array
	{
		return McpTools::manifest(static::canReportsAll(), static::canAction(self::ACTION_VIEW_USE), static::canAction(self::ACTION_VIEW_RUN));
	}

	/** Оценка работы менеджеров за период (инструмент toolsai_manager_scores). */
	public static function managerScores(array $query, $nav = null, $server = null): array
	{
		if(!static::canReportsAll())
		{
			throw new RestException('Нет права на этот отчёт: «Статистика по всему порталу» выдаётся на странице прав модуля shef.toolsai', 'ACCESS_DENIED', \CRestServer::STATUS_FORBIDDEN);
		}
		[$args, $error] = McpTools::parse($query, new \DateTimeImmutable());
		if($error !== null)
		{
			throw new RestException($error[1], $error[0], \CRestServer::STATUS_WRONG_REQUEST);
		}
		['scores' => $scores, 'truncated' => $truncated] = static::scores($args);

		return McpTools::managerScores($scores, $args, static::departmentUsers($args['departmentId']), $truncated, static::names(McpTools::userIds($scores)), McpTools::url(static::host(), $args));
	}


	/** Сколько строк истории и проверок просматривается до отбора по правам CRM. */
	public const SCAN_MAX = 5000;
	/** Сколько ID за один запрос прав CRM. */
	public const VISIBLE_CHUNK = 200;
	public const ACTION_VIEW_USE = 'view.use';
	public const ACTION_VIEW_RUN = 'view.run';
	/** Ключ запроса «оценить сейчас» помнится сутки. */
	public const IDEM_TTL = 86400;
	private const IDEM_PREFIX = 'MCP_IDEM_';
	private const NOT_FOUND = 'Запись недоступна или не найдена';

	/** Сделки под риском (инструмент toolsai_risk_deals). */
	public static function riskDeals(array $query, $nav = null, $server = null): array
	{
		$userId = static::requireAction(self::ACTION_VIEW_USE);
		$args = static::args(McpQuery::riskDeals($query));
		$rows = static::riskCandidates($args, self::SCAN_MAX);
		$scanned = count($rows);
		$visible = static::visibleAll($userId, EntityType::DEAL, array_map(static fn(array $r): int => (int)$r['ENTITY_ID'], $rows));
		$rows = array_values(array_filter($rows, static fn(array $r): bool => isset($visible[(int)$r['ENTITY_ID']])));
		$slice = array_slice($rows, $args['offset'], $args['limit']);
		$names = static::names(array_values(array_unique(array_filter(array_map(static fn(array $r): int => (int)($r['ASSIGNED'] ?? 0), $slice)))));
		$items = [];
		foreach($slice as $row)
		{
			$id = (int)$row['ENTITY_ID'];
			$manager = (int)($row['ASSIGNED'] ?? 0);
			$items[] = [
				'id' => $id,
				'title' => McpTools::text($visible[$id]['title']),
				'risk' => (int)$row['RISK'],
				'why' => McpTools::text((string)$row['WHY'], McpQuery::TEXT_LONG),
				'nextStep' => McpTools::text((string)$row['NEXT_STEP'], McpQuery::TEXT_LONG),
				'managerId' => $manager,
				'managerName' => $manager > 0 ? McpTools::text($names[$manager] ?? '#'.$manager, 80) : '',
				'checkedAt' => McpQuery::time((int)$row['CHECKED_AT']),
				'url' => static::recordUrl(EntityType::DEAL, $id),
			];
		}

		return static::scanNote(McpQuery::pageOf($items, $args['offset'], count($rows)), $scanned >= self::SCAN_MAX);
	}

	/** Вердикт и история риска записи (инструмент toolsai_record_analysis). */
	public static function recordAnalysis(array $query, $nav = null, $server = null): array
	{
		$userId = static::requireAction(self::ACTION_VIEW_USE);
		$args = static::args(McpQuery::recordAnalysis($query));
		$type = static::requireType($args['entityTypeId']);
		$record = static::requireRecord($userId, $args['entityTypeId'], $args['id'], false);
		$check = static::lastVerdict($args['entityTypeId'], $args['id']);
		['rows' => $rows, 'total' => $total] = static::historyRows($args['entityTypeId'], $args['id'], $args['offset'], $args['limit']);
		$items = array_map(static fn(array $r): array => [
			'at' => McpQuery::time($r['at']),
			'risk' => $r['risk'],
			'why' => McpTools::text($r['why'], McpQuery::TEXT_LONG),
			'action' => McpTools::text($r['action'], McpQuery::TEXT_LONG),
			'marked' => $r['marked'],
		], $rows);

		return ['record' => static::recordCard($type, $args['entityTypeId'], $args['id'], $record['title'])] + [
			'latest' => $check === null ? null : [
				'at' => McpQuery::time($check['at']),
				'risk' => $check['risk'],
				'why' => McpTools::text($check['why'], McpQuery::TEXT_LONG),
				'nextStep' => McpTools::text($check['nextStep'], McpQuery::TEXT_LONG),
			],
		] + McpQuery::pageOf($items, $args['offset'], $total);
	}

	/** Оценить запись сейчас (инструмент toolsai_analyze_now): расходует квоту, повтор по requestId — нет. */
	public static function analyzeNow(array $query, $nav = null, $server = null): array
	{
		$userId = static::requireAction(self::ACTION_VIEW_RUN);
		$args = static::args(McpQuery::analyzeNow($query));
		static::requireType($args['entityTypeId']);
		static::requireRecord($userId, $args['entityTypeId'], $args['id'], true);

		$key = hash('sha256', $userId."\n".McpTools::METHOD_ANALYZE_NOW."\n".$args['requestId']);
		$answer = static::locked($key, static function() use ($key, $args): array
		{
			$known = static::idemGet($key);
			if($known !== null)
			{
				if($known['entityTypeId'] !== $args['entityTypeId'] || $known['id'] !== $args['id'])
				{
					throw new RestException('Этот requestId уже использован для другой записи — возьмите новый', 'INVALID_ARGUMENT', \CRestServer::STATUS_WRONG_REQUEST);
				}

				return ['replayed' => true] + $known['result'];
			}
			$before = static::lastVerdict($args['entityTypeId'], $args['id']);
			$run = static::runAnalysis($args['entityTypeId'], $args['id']);
			if(($run['reason'] ?? '') === \Shef\ToolsAiCrm\Robot\AnalyzeNow::REASON_QUOTA)
			{
				throw new RestException(McpTools::text((string)$run['message'], 600), 'QUOTA_EXCEEDED', \CRestServer::STATUS_FORBIDDEN);
			}
			$after = static::lastVerdict($args['entityTypeId'], $args['id']);
			$result = [
				'status' => (string)$run['status'],
				'reason' => (string)$run['reason'],
				'message' => $run['status'] === \Shef\ToolsAiCrm\Robot\AnalyzeNow::ERROR ? 'Анализ не удался, повторите позже' : McpTools::text((string)$run['message'], 600),
				'before' => static::verdictView($before),
				'after' => static::verdictView($after),
				'url' => static::recordUrl($args['entityTypeId'], $args['id']),
			];
			// Платный исход помним: повтор того же подтверждения не тратит квоту ещё раз
			if(in_array($run['status'], [\Shef\ToolsAiCrm\Robot\AnalyzeNow::DONE, \Shef\ToolsAiCrm\Robot\AnalyzeNow::SKIPPED], true))
			{
				static::idemSet($key, ['entityTypeId' => $args['entityTypeId'], 'id' => $args['id'], 'result' => $result]);
			}

			return $result;
		});
		if($answer === null)
		{
			throw new RestException('Запрос с этим requestId уже выполняется — повторите позже', 'REQUEST_IN_PROGRESS', \CRestServer::STATUS_WRONG_REQUEST);
		}

		return $answer;
	}

	/** Отметка «отработано» или «риск под контролем» (инструмент toolsai_mark_record). */
	public static function markRecord(array $query, $nav = null, $server = null): array
	{
		$userId = static::requireAction(self::ACTION_VIEW_USE);
		$args = static::args(McpQuery::markRecord($query));
		$type = static::requireType($args['entityTypeId']);
		static::requireRecord($userId, $args['entityTypeId'], $args['id'], true);

		$previous = AckValue::parse(static::currentMark($type, $args['id'], $args['role']));
		if($previous !== null)
		{
			return ['status' => 'already', 'previous' => static::markView($previous), 'current' => static::markView($previous)];
		}
		$result = static::applyMark($type, $args['id'], $args['role'], $userId, $args['reason']);
		if($result['error'] !== null)
		{
			[$code, $status] = match($result['code'])
			{
				AckMark::ERROR_FORBIDDEN => ['ACCESS_DENIED', \CRestServer::STATUS_FORBIDDEN],
				AckMark::ERROR_REASON => ['INVALID_ARGUMENT', \CRestServer::STATUS_WRONG_REQUEST],
				default => ['MARK_FAILED', \CRestServer::STATUS_INTERNAL],
			};
			throw new RestException((string)$result['error'], $code, $status);
		}

		return ['status' => 'marked', 'previous' => null, 'current' => static::markView(AckValue::parse($result['value']))];
	}

	/** Дела старшему (инструмент toolsai_escalations). */
	public static function escalations(array $query, $nav = null, $server = null): array
	{
		$userId = static::requireAction(self::ACTION_VIEW_USE);
		$args = static::args(McpQuery::escalations($query));
		$raw = static::escalationRows(self::SCAN_MAX);
		$candidates = array_values(array_filter($raw, static fn(array $r): bool => EntityType::isSupportedId((int)$r['ENTITY_TYPE_ID'])));
		$ids = [];
		foreach($candidates as $row)
		{
			$ids[(int)$row['ENTITY_TYPE_ID']][] = (int)$row['ENTITY_ID'];
		}
		$visible = [];
		foreach($ids as $typeId => $list)
		{
			$visible[$typeId] = static::visibleAll($userId, $typeId, $list, true);
		}
		$now = time();
		$rows = [];
		foreach($candidates as $row)
		{
			$typeId = (int)$row['ENTITY_TYPE_ID'];
			$id = (int)$row['ENTITY_ID'];
			$record = $visible[$typeId][$id] ?? null;
			if($record === null)
			{
				continue;
			}
			$term = McpQuery::deadline((int)$row['ESCALATED_AT'], AckValue::parse($record['ack']) !== null, $now);
			if(!$args['overdueOnly'] || $term['overdue'])
			{
				$rows[] = ['row' => $row, 'record' => $record, 'term' => $term];
			}
		}
		$items = [];
		foreach(array_slice($rows, $args['offset'], $args['limit']) as ['row' => $row, 'record' => $record, 'term' => $term])
		{
			$typeId = (int)$row['ENTITY_TYPE_ID'];
			$items[] = [
				'entityTypeId' => $typeId,
				'id' => (int)$row['ENTITY_ID'],
				'title' => McpTools::text($record['title']),
				'url' => static::recordUrl($typeId, (int)$row['ENTITY_ID']),
				'risk' => (int)$row['RISK'],
				'why' => McpTools::text((string)$row['WHY'], McpQuery::TEXT_LONG),
				'escalatedAt' => McpQuery::time((int)$row['ESCALATED_AT']),
				'deadline' => McpQuery::time($term['deadline']),
				'state' => $term['state'],
				'overdue' => $term['overdue'],
			];
		}

		return static::scanNote(McpQuery::pageOf($items, $args['offset'], count($rows)), count($raw) >= self::SCAN_MAX);
	}

	/** Подробные оценки менеджера (инструмент toolsai_manager_details). */
	public static function managerDetails(array $query, $nav = null, $server = null): array
	{
		if(!static::canReportsAll())
		{
			throw new RestException('Нет права на этот отчёт: «Статистика по всему порталу» выдаётся на странице прав модуля shef.toolsai', 'ACCESS_DENIED', \CRestServer::STATUS_FORBIDDEN);
		}
		$userId = static::userId();
		$args = static::args(McpQuery::managerDetails($query));
		$rows = [];
		$raw = static::managerRows($args, self::SCAN_MAX);
		foreach($raw as $row)
		{
			$score = McpQuery::score($row['EXTRA'] ?? '');
			if($score !== null)
			{
				$rows[] = ['type' => (int)$row['ENTITY_TYPE_ID'], 'id' => (int)$row['ENTITY_ID'], 'at' => (int)$row['AT']] + $score;
			}
		}
		$scanned = count($raw);
		$ids = [];
		foreach($rows as $row)
		{
			$ids[$row['type']][] = $row['id'];
		}
		$visible = [];
		foreach($ids as $typeId => $list)
		{
			$visible[$typeId] = static::visibleAll($userId, $typeId, $list);
		}
		// Динамика и сводка — только по оценкам записей, которые сотрудник вправе читать
		$rows = array_values(array_filter($rows, static fn(array $r): bool => isset($visible[$r['type']][$r['id']])));
		$items = [];
		foreach(array_slice($rows, $args['offset'], $args['limit']) as $row)
		{
			$items[] = [
				'at' => McpQuery::time($row['at']),
				'score' => $row['score'],
				'entityTypeId' => $row['type'],
				'id' => $row['id'],
				'title' => McpTools::text($visible[$row['type']][$row['id']]['title']),
				'url' => static::recordUrl($row['type'], $row['id']),
				'review' => $row['review'],
			];
		}
		$name = static::names([$args['userId']])[$args['userId']] ?? '#'.$args['userId'];

		return [
			'manager' => ['userId' => $args['userId'], 'name' => McpTools::text($name, 80)],
			'period' => ['from' => $args['period']->getFromValue(), 'to' => $args['period']->getToValue()],
			'summary' => McpQuery::summary(array_column($rows, 'score')),
		] + static::scanNote(McpQuery::pageOf($items, $args['offset'], count($rows)), $scanned >= self::SCAN_MAX);
	}

	/** Право сотрудника из токена: любое действие ролей shef.toolsai. */
	protected static function canAction(string $action): bool
	{
		$id = (int)CurrentUser::get()->getId();

		return $id > 0 && (new \Shef\ToolsAi\Public\Service\AccessService())->can($action, $id);
	}

	/** Сотрудник из токена, нет — отказ. */
	protected static function userId(): int
	{
		$id = (int)CurrentUser::get()->getId();
		if($id <= 0)
		{
			throw new RestException('Вызов без сотрудника: нужен токен сотрудника', 'ACCESS_DENIED', \CRestServer::STATUS_FORBIDDEN);
		}

		return $id;
	}

	/** Сотрудник из токена с правом $action ролей shef.toolsai. */
	private static function requireAction(string $action): int
	{
		$id = static::userId();
		if(!static::canAction($action))
		{
			throw new RestException('Нет права «'.($action === self::ACTION_VIEW_RUN ? 'Вид AI: запускать AI' : 'Вид AI: открывать').'»: оно выдаётся на странице прав модуля shef.toolsai', 'ACCESS_DENIED', \CRestServer::STATUS_FORBIDDEN);
		}

		return $id;
	}

	/** @param array{0: ?array, 1: ?array{0: string, 1: string}} $parsed */
	private static function args(array $parsed): array
	{
		if($parsed[1] !== null)
		{
			throw new RestException($parsed[1][1], $parsed[1][0], \CRestServer::STATUS_WRONG_REQUEST);
		}

		return (array)$parsed[0];
	}

	private static function requireType(int $entityTypeId): EntityType
	{
		$type = EntityTypes::get($entityTypeId);
		if($type === null)
		{
			throw new RestException('Анализ этого типа записей не поддерживается', 'INVALID_ARGUMENT', \CRestServer::STATUS_WRONG_REQUEST);
		}

		return $type;
	}

	/**
	 * Запись, доступная сотруднику (для изменения — ещё и право менять); иначе один и тот же отказ
	 * для чужой и отсутствующей записи.
	 *
	 * @return array{title: string, assigned: int, ack: ?string}
	 */
	private static function requireRecord(int $userId, int $entityTypeId, int $id, bool $forUpdate): array
	{
		$record = static::record($userId, $entityTypeId, $id, $forUpdate);
		if($record === null)
		{
			throw new RestException(self::NOT_FOUND, 'ACCESS_DENIED', \CRestServer::STATUS_FORBIDDEN);
		}

		return $record;
	}

	/**
	 * Запись по правам CRM сотрудника: null — нет, не читается (или не меняется при $forUpdate).
	 *
	 * @return ?array{title: string, assigned: int, ack: ?string}
	 */
	protected static function record(int $userId, int $entityTypeId, int $id, bool $forUpdate): ?array
	{
		if(!Loader::includeModule('crm'))
		{
			return null;
		}
		$container = \Bitrix\Crm\Service\Container::getInstance();
		$item = $container->getFactory($entityTypeId)?->getItemsFilteredByPermissions(['filter' => ['=ID' => $id], 'limit' => 1], $userId)[0] ?? null;
		if($item === null || ($forUpdate && !$container->getUserPermissions($userId)->item()->canUpdateItem($item)))
		{
			return null;
		}

		return static::describe($item);
	}

	/**
	 * Из $ids — доступные сотруднику для чтения: ID => название, ответственный, отметка старшего.
	 *
	 * @param list<int> $ids
	 * @return array<int, array{title: string, assigned: int, ack: ?string}>
	 */
	private static function visibleAll(int $userId, int $entityTypeId, array $ids, bool $withAck = false): array
	{
		$result = [];
		foreach(array_chunk(array_values(array_unique($ids)), self::VISIBLE_CHUNK) as $chunk)
		{
			$result += static::visible($userId, $entityTypeId, $chunk, $withAck);
		}

		return $result;
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, array{title: string, assigned: int, ack: ?string}>
	 */
	protected static function visible(int $userId, int $entityTypeId, array $ids, bool $withAck = false): array
	{
		if($ids === [] || !Loader::includeModule('crm'))
		{
			return [];
		}
		$result = [];
		foreach(\Bitrix\Crm\Service\Container::getInstance()->getFactory($entityTypeId)?->getItemsFilteredByPermissions(['filter' => ['@ID' => $ids]] + ($withAck ? [] : ['select' => ['ID', 'TITLE', 'ASSIGNED_BY_ID']]), $userId) ?? [] as $item)
		{
			$result[(int)$item->getId()] = static::describe($item);
		}

		return $result;
	}

	private static function describe(object $item): array
	{
		$ack = \Shef\ToolsAiCrm\Analysis\EntityFields::ACK_SENIOR;
		$hasAck = $item->hasField($ack);

		return [
			'title' => (string)$item->getTitle(),
			'assigned' => (int)$item->getAssignedById(),
			'ack' => $hasAck && is_string($item->get($ack)) ? $item->get($ack) : null,
		];
	}

	/** Карточка записи для ответа. */
	private static function recordCard(EntityType $type, int $entityTypeId, int $id, string $title): array
	{
		return ['entityTypeId' => $entityTypeId, 'type' => $type->noun, 'id' => $id, 'title' => McpTools::text($title), 'url' => static::recordUrl($entityTypeId, $id)];
	}

	/** Адрес карточки: внешний адрес портала (если задан) и штатный путь CRM. */
	protected static function recordUrl(int $entityTypeId, int $id): string
	{
		$router = Loader::includeModule('crm') ? static fn(int $t, int $i) => \Bitrix\Crm\Service\Container::getInstance()->getRouter()->getItemDetailUrl($t, $i) : null;

		return static::host().LastChecks::url($entityTypeId, $id, $router);
	}

	/** Последняя проверка записи: время, риск (null — пропуск), причина, следующее действие. */
	protected static function lastVerdict(int $entityTypeId, int $id): ?array
	{
		$row = EntityCheckTable::getByEntity($entityTypeId, $id);
		if($row === null)
		{
			return null;
		}

		return [
			'at' => $row['CHECKED_AT'] instanceof \Bitrix\Main\Type\DateTime ? $row['CHECKED_AT']->getTimestamp() : 0,
			'risk' => ($row['SKIPPED'] ?? 'N') === 'Y' ? null : (int)$row['RISK'],
			'why' => (string)($row['WHY'] ?? ''),
			'nextStep' => (string)($row['NEXT_STEP'] ?? ''),
		];
	}

	private static function verdictView(?array $verdict): ?array
	{
		return $verdict === null ? null : [
			'at' => McpQuery::time($verdict['at']),
			'risk' => $verdict['risk'],
			'why' => McpTools::text($verdict['why'], McpQuery::TEXT_LONG),
			'nextStep' => McpTools::text($verdict['nextStep'], McpQuery::TEXT_LONG),
		];
	}

	private static function markView(?array $mark): ?array
	{
		return $mark === null ? null : ['userId' => $mark['userId'], 'at' => McpQuery::time($mark['at']), 'byAdmin' => $mark['byAdmin']];
	}

	/** Результат с пометкой «просмотрена только часть»: сначала отбор по правам, потому счёт неполный. */
	private static function scanNote(array $result, bool $partial): array
	{
		if($partial)
		{
			$result['partial'] = true;
			$result['note'] = 'Просмотрены последние '.self::SCAN_MAX.' записей: список и total могут быть неполными.';
		}

		return $result;
	}

	/** Запуск анализа записи — Robot\AnalyzeNow (лицензия, квота, блокировка типа, профиль). */
	protected static function runAnalysis(int $entityTypeId, int $id): array
	{
		return \Shef\ToolsAiCrm\Robot\AnalyzeNow::run($entityTypeId, $id);
	}

	/** Текущая отметка записи (строка поля). */
	protected static function currentMark(EntityType $type, int $id, string $role): ?string
	{
		return AckMark::current($type, $id, $role);
	}

	/** Постановка отметки от имени сотрудника из токена. */
	protected static function applyMark(EntityType $type, int $id, string $role, int $userId, string $reason): array
	{
		return AckMark::apply($type, $id, $role, $userId, (bool)CurrentUser::get()->isAdmin(), $reason);
	}

	/**
	 * Выполнить под блокировкой ключа; null — тот же запрос уже выполняется.
	 */
	protected static function locked(string $key, \Closure $work): ?array
	{
		$group = 'shef.toolsaicrm.mcp.idem.'.substr($key, 0, 32);
		$lock = new Pid($group);
		if(!$lock->add())
		{
			return null;
		}
		try
		{
			if(count(glob(Pid::getBasePath($group).'/*.lock') ?: []) > 1)
			{
				return null;
			}

			return $work();
		}
		finally
		{
			$lock->remove();
		}
	}

	/** @return ?array{entityTypeId: int, id: int, result: array} */
	protected static function idemGet(string $key): ?array
	{
		$data = json_decode((string)Option::get(Constants::MODULE_ID, self::IDEM_PREFIX.substr($key, 0, 32), ''), true);
		if(!is_array($data) || (int)($data['at'] ?? 0) < time() - self::IDEM_TTL || !is_array($data['result'] ?? null))
		{
			return null;
		}

		return ['entityTypeId' => (int)$data['entityTypeId'], 'id' => (int)$data['id'], 'result' => $data['result']];
	}

	protected static function idemSet(string $key, array $data): void
	{
		foreach(Option::getForModule(Constants::MODULE_ID) as $name => $value)
		{
			if(str_starts_with((string)$name, self::IDEM_PREFIX) && (int)(json_decode((string)$value, true)['at'] ?? 0) < time() - self::IDEM_TTL)
			{
				Option::delete(Constants::MODULE_ID, ['name' => $name]);
			}
		}
		Option::set(Constants::MODULE_ID, self::IDEM_PREFIX.substr($key, 0, 32), json_encode(['at' => time()] + $data, JSON_UNESCAPED_UNICODE));
	}

	/**
	 * Открытые сделки с риском не ниже порога, по убыванию риска: проверки анализа.
	 *
	 * @return list<array{ENTITY_ID: int, RISK: int, WHY: string, NEXT_STEP: string, CHECKED_AT: int, ASSIGNED: int}>
	 */
	protected static function riskCandidates(array $args, int $limit): array
	{
		if(!Loader::includeModule('crm'))
		{
			throw new RestException('Модуль CRM не установлен', 'CRM_NOT_INSTALLED', \CRestServer::STATUS_WRONG_REQUEST);
		}
		$filter = ['=ENTITY_TYPE_ID' => EntityType::DEAL, '=SKIPPED' => 'N', '>=RISK' => $args['minRisk'], '=DEAL.CLOSED' => 'N'];
		if($args['categoryId'] >= 0)
		{
			$filter['=DEAL.CATEGORY_ID'] = $args['categoryId'];
		}
		if($args['managerId'] > 0)
		{
			$filter['=DEAL.ASSIGNED_BY_ID'] = $args['managerId'];
		}
		try
		{
			$list = EntityCheckTable::getList([
				'select' => ['ENTITY_ID', 'RISK', 'WHY', 'NEXT_STEP', 'CHECKED_AT', 'ASSIGNED' => 'DEAL.ASSIGNED_BY_ID'],
				'filter' => $filter,
				'order' => ['RISK' => 'DESC', 'ENTITY_ID' => 'ASC'],
				'limit' => $limit,
				'runtime' => [new Reference('DEAL', \Bitrix\Crm\DealTable::class, Join::on('this.ENTITY_ID', 'ref.ID'))],
			])->fetchAll();
		}
		catch(\Throwable $throwable)
		{
			Container::getLogger(self::class)?->error($throwable);
			throw new RestException('Список сейчас недоступен, повторите позже', 'REPORT_UNAVAILABLE', \CRestServer::STATUS_INTERNAL);
		}

		return array_map(static fn(array $r): array => [
			'ENTITY_ID' => (int)$r['ENTITY_ID'], 'RISK' => (int)$r['RISK'], 'WHY' => (string)$r['WHY'], 'NEXT_STEP' => (string)$r['NEXT_STEP'],
			'CHECKED_AT' => $r['CHECKED_AT'] instanceof \Bitrix\Main\Type\DateTime ? $r['CHECKED_AT']->getTimestamp() : 0, 'ASSIGNED' => (int)$r['ASSIGNED'],
		], $list);
	}

	/**
	 * Записи, по которым звали старшего, свежие первыми.
	 *
	 * @return list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int, RISK: int, WHY: string, ESCALATED_AT: int}>
	 */
	protected static function escalationRows(int $limit): array
	{
		try
		{
			$list = EntityCheckTable::getList([
				'select' => ['ENTITY_TYPE_ID', 'ENTITY_ID', 'RISK', 'WHY', 'ESCALATED_AT'],
				'filter' => ['!==ESCALATED_AT' => null],
				'order' => ['ESCALATED_AT' => 'DESC', 'ID' => 'DESC'],
				'limit' => $limit,
			])->fetchAll();
		}
		catch(\Throwable $throwable)
		{
			Container::getLogger(self::class)?->error($throwable);
			throw new RestException('Список сейчас недоступен, повторите позже', 'REPORT_UNAVAILABLE', \CRestServer::STATUS_INTERNAL);
		}

		return array_map(static fn(array $r): array => [
			'ENTITY_TYPE_ID' => (int)$r['ENTITY_TYPE_ID'], 'ENTITY_ID' => (int)$r['ENTITY_ID'], 'RISK' => (int)$r['RISK'], 'WHY' => (string)$r['WHY'],
			'ESCALATED_AT' => $r['ESCALATED_AT'] instanceof \Bitrix\Main\Type\DateTime ? $r['ESCALATED_AT']->getTimestamp() : 0,
		], $list);
	}

	/**
	 * История анализа записи, свежие первыми.
	 *
	 * @return array{rows: list<array{at: int, risk: int, why: string, action: string, marked: bool}>, total: int}
	 */
	protected static function historyRows(int $entityTypeId, int $id, int $offset, int $limit): array
	{
		$filter = ['=ENTITY_TYPE_ID' => $entityTypeId, '=ENTITY_ID' => $id];
		try
		{
			$total = HistoryTable::getCount($filter);
			$list = HistoryTable::getList(['filter' => $filter, 'order' => ['CREATED_AT' => 'DESC', 'ID' => 'DESC'], 'limit' => $limit, 'offset' => $offset])->fetchAll();
		}
		catch(\Throwable $throwable)
		{
			Container::getLogger(self::class)?->error($throwable);
			throw new RestException('История сейчас недоступна, повторите позже', 'REPORT_UNAVAILABLE', \CRestServer::STATUS_INTERNAL);
		}

		return ['total' => (int)$total, 'rows' => array_map(static fn(array $r): array => [
			'at' => $r['CREATED_AT'] instanceof \Bitrix\Main\Type\DateTime ? $r['CREATED_AT']->getTimestamp() : 0,
			'risk' => (int)$r['RISK'], 'why' => (string)($r['WHY'] ?? ''), 'action' => (string)($r['ACTION'] ?? ''), 'marked' => ($r['MARKED'] ?? 'N') === 'Y',
		], $list)];
	}

	/**
	 * Оценки менеджера за период по записям (тот же источник, что у отчёта), свежие первыми.
	 *
	 * @param array{period: Period, userId: int} $args
	 * @return list<array{ENTITY_TYPE_ID: mixed, ENTITY_ID: mixed, AT: int, EXTRA: mixed}>
	 */
	protected static function managerRows(array $args, int $limit): array
	{
		if(!Loader::includeModule('crm'))
		{
			throw new RestException('Модуль CRM не установлен', 'CRM_NOT_INSTALLED', \CRestServer::STATUS_WRONG_REQUEST);
		}
		try
		{
			$connection = Application::getConnection();
			$table = HistoryTable::getTableName();
			if(!$connection->isTableExists($table))
			{
				return [];
			}
			$helper = $connection->getSqlHelper();
			$toDb = static fn(\DateTimeImmutable $d): string => $helper->convertToDbDateTime(new \Bitrix\Main\Type\DateTime($d->format('Y-m-d H:i:s'), 'Y-m-d H:i:s'));
			$ownerTables = AnalysisOwners::tables(array_map(
				static fn(array $row): int => (int)$row['ENTITY_TYPE_ID'],
				$connection->query(AnalysisOwners::typesSql($helper->quote(DealProfileTable::getTableName()), $helper->quote(EntityCheckTable::getTableName())))->fetchAll()
			));
			$sql = ManagerScores::detailsSql($ownerTables, $helper->quote($table), $toDb($args['period']->from), $toDb($args['period']->till), $args['userId'], $limit);
			$rows = $connection->query($sql)->fetchAll();
		}
		catch(\Throwable $throwable)
		{
			Container::getLogger(self::class)?->error($throwable);
			throw new RestException('Отчёт сейчас недоступен, повторите позже', 'REPORT_UNAVAILABLE', \CRestServer::STATUS_INTERNAL);
		}

		return array_map(static fn(array $r): array => [
			'ENTITY_TYPE_ID' => $r['ENTITY_TYPE_ID'], 'ENTITY_ID' => $r['ENTITY_ID'], 'EXTRA' => $r['EXTRA'],
			'AT' => $r['CREATED_AT'] instanceof \Bitrix\Main\Type\DateTime ? $r['CREATED_AT']->getTimestamp() : (int)strtotime((string)$r['CREATED_AT']),
		], $rows);
	}

	/** Право сотрудника из токена: роли доступа shef.toolsai. */
	protected static function canReportsAll(): bool
	{
		return static::canAction(self::ACTION_REPORTS_ALL);
	}

	/**
	 * Оценки менеджеров за период из истории анализа: тот же запрос, что у отчёта
	 * «Оценка работы менеджеров» — сделки, лиды, смарт-процессы.
	 *
	 * @param array{period: \Shef\ToolsAiCrm\Rest\Period, userId: int} $args
	 * @return array{scores: list<array{user: int, count: int, avg: float, min: int}>, truncated: bool}
	 */
	protected static function scores(array $args): array
	{
		if(!Loader::includeModule('crm'))
		{
			throw new RestException('Модуль CRM не установлен', 'CRM_NOT_INSTALLED', \CRestServer::STATUS_WRONG_REQUEST);
		}
		try
		{
			$connection = Application::getConnection();
			$table = HistoryTable::getTableName();
			if(!$connection->isTableExists($table))
			{
				return ['scores' => [], 'truncated' => false];
			}
			$helper = $connection->getSqlHelper();
			$toDb = static fn(\DateTimeImmutable $d): string => $helper->convertToDbDateTime(new \Bitrix\Main\Type\DateTime($d->format('Y-m-d H:i:s'), 'Y-m-d H:i:s'));
			$ownerTables = AnalysisOwners::tables(array_map(
				static fn(array $row): int => (int)$row['ENTITY_TYPE_ID'],
				$connection->query(AnalysisOwners::typesSql(
					$helper->quote(DealProfileTable::getTableName()),
					$helper->quote(EntityCheckTable::getTableName())
				))->fetchAll()
			));
			$sql = ManagerScores::historySql($ownerTables, $helper->quote($table), $toDb($args['period']->from), $toDb($args['period']->till), $args['userId'], self::HISTORY_LIMIT);
			$rows = $connection->query($sql)->fetchAll();
		}
		catch(\Throwable $throwable)
		{
			Container::getLogger(self::class)?->error($throwable);
			throw new RestException('Отчёт сейчас недоступен, повторите позже', 'REPORT_UNAVAILABLE', \CRestServer::STATUS_INTERNAL);
		}

		return ['scores' => ManagerScores::aggregate($rows), 'truncated' => count($rows) >= self::HISTORY_LIMIT];
	}

	/** Сотрудники отдела с подотделами (как фильтр «Отдел» отчёта); 0 — без фильтра. @return ?list<int> */
	protected static function departmentUsers(int $department): ?array
	{
		if($department <= 0)
		{
			return null;
		}
		if(!Loader::includeModule('intranet'))
		{
			throw new RestException('Фильтр по отделу недоступен: нет модуля intranet. Уберите departmentId', 'INVALID_ARGUMENT', \CRestServer::STATUS_WRONG_REQUEST);
		}
		$parents = [];
		foreach((array)(\CIntranetUtils::GetStructure()['DATA'] ?? []) as $id => $section)
		{
			$parents[(int)$id] = (int)($section['IBLOCK_SECTION_ID'] ?? 0);
		}
		$users = [];
		$list = \CUser::GetList('ID', 'ASC', ['UF_DEPARTMENT' => McpTools::expandDepartment($department, $parents)], ['FIELDS' => ['ID']]);
		while($row = $list->Fetch())
		{
			$users[] = (int)$row['ID'];
		}

		return $users;
	}

	/** @param list<int> $ids @return array<int, string> «Фамилия Имя», как в отчёте */
	protected static function names(array $ids): array
	{
		$names = [];
		if($ids !== [])
		{
			foreach(UserTable::getList(['select' => ['ID', 'NAME', 'LAST_NAME'], 'filter' => ['@ID' => $ids]])->fetchAll() as $row)
			{
				$name = trim($row['LAST_NAME'].' '.$row['NAME']);
				// Без имени — пусто: логин бывает почтой, модели его не отдаём (будет «#ID»)
				if($name !== '')
				{
					$names[(int)$row['ID']] = $name;
				}
			}
		}

		return $names;
	}

	/**
	 * Внешний адрес портала для ссылок: DEF_publicurl shef.toolsai, иначе ai::public_url;
	 * нет — ссылка от корня портала (не по заголовку Host запроса).
	 */
	protected static function host(): string
	{
		try
		{
			$url = rtrim(trim((string)Option::get(\Shef\ToolsAiCrm\Main\Constants::CORE_MODULE_ID, 'DEF_publicurl', '')), '/');
			// только адрес сайта: http(s) без пробелов, кавычек и скобок
			$url = preg_match('~^https?://[^\s"\'<>\\\\]+$~i', $url) ? $url : '';
		}
		catch(\Throwable)
		{
			$url = '';
		}

		return $url !== '' ? $url : rtrim((string)Option::get('ai', 'public_url', ''), '/');
	}
}
