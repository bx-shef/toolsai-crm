<?php declare(strict_types=1);

namespace Shef\ToolsAiCrm\Rest;

use Shef\ToolsAiCrm\Integration\Links;

/**
 * Отчёт «Оценка работы менеджеров» для AI-помощника через MCP-сервер
 * toolsai-mcp: манифест инструмента, разбор аргументов и счёт ответа.
 * REST-методы — Integration\Rest\Service, область shef_toolsaicrm.
 *
 * | инструмент | метод | страница | право |
 * |---|---|---|---|
 * | toolsai_manager_scores | shef.toolsaicrm.report.managerscores | «Оценка работы менеджеров» | shef.toolsai: «Статистика по всему порталу» (reports.all) |
 *
 * Имя инструмента то же, что было у shef.toolsai (shef.toolsai.report.managerscores),
 * — клиенты MCP его знают. Право — того, чьим токеном вызван метод, не шире
 * страницы: нет права — инструмента нет в манифесте и метод отказывает. Ответ —
 * для модели: имена и ID, период, ссылка на страницу, без HTML; список — до 50.
 *
 * Чистый класс — tests/mcp_test.php.
 */
final class McpTools
{
	public const SCOPE = 'shef_toolsaicrm';
	public const METHOD_MANIFEST = 'shef.toolsaicrm.mcp.tools';
	public const METHOD_MANAGER_SCORES = 'shef.toolsaicrm.report.managerscores';
	public const TOOL_MANAGER_SCORES = 'toolsai_manager_scores';
	public const TOOL_RISK_DEALS = 'toolsai_risk_deals';
	public const METHOD_RISK_DEALS = 'shef.toolsaicrm.riskdeals';
	public const TOOL_RECORD_ANALYSIS = 'toolsai_record_analysis';
	public const METHOD_RECORD_ANALYSIS = 'shef.toolsaicrm.recordanalysis';
	public const TOOL_ANALYZE_NOW = 'toolsai_analyze_now';
	public const METHOD_ANALYZE_NOW = 'shef.toolsaicrm.analyzenow';
	public const TOOL_MARK_RECORD = 'toolsai_mark_record';
	public const METHOD_MARK_RECORD = 'shef.toolsaicrm.markrecord';
	public const TOOL_ESCALATIONS = 'toolsai_escalations';
	public const METHOD_ESCALATIONS = 'shef.toolsaicrm.escalations';
	public const TOOL_MANAGER_DETAILS = 'toolsai_manager_details';
	public const METHOD_MANAGER_DETAILS = 'shef.toolsaicrm.managerdetails';

	public const LIMIT_DEFAULT = 30;
	public const LIMIT_MAX = 50;
	/** Потолок текста имени в ответе модели. */
	public const TEXT_MAX = 200;

	/**
	 * Манифест для сотрудника: что открыто его правам shef.toolsai.
	 *
	 * @param bool $all «Статистика по всему порталу» (reports.all): оценка менеджеров
	 * @param bool $view «Вид AI: открывать» (view.use): записи, их анализ, дела, отметки
	 * @param bool $run «Вид AI: запускать AI» (view.run): оценить запись сейчас
	 * @return list<array<string, mixed>>
	 */
	public static function manifest(bool $all, bool $view = false, bool $run = false): array
	{
		$tools = [];
		if($view)
		{
			array_push($tools, static::riskDealsTool(), static::recordAnalysisTool(), static::escalationsTool());
		}
		if($run)
		{
			$tools[] = static::analyzeNowTool();
		}
		if($view)
		{
			$tools[] = static::markRecordTool();
		}
		if($all)
		{
			$tools[] = static::managerScoresTool();
			$tools[] = static::managerDetailsTool();
		}

		return $tools;
	}

	/** @return array<string, mixed> */
	private static function managerScoresTool(): array
	{
		return [
			'name' => self::TOOL_MANAGER_SCORES,
			'title' => 'Оценка работы менеджеров по сделкам',
			'description' => 'Оценка работы менеджеров (0–100 баллов), которую AI ставит при анализе сделок по звонкам, письмам и чатам, — по ответственным за период: имя, ID, оценок, средний балл, минимум, место. Для вопросов «кто сколько баллов набрал», «как работают ответственные». Возвращает период и ссылку на отчёт «Оценка работы менеджеров».',
			'method' => self::METHOD_MANAGER_SCORES,
			'kind' => 'read',
			'input' => ['type' => 'object', 'properties' => static::filterSchema() + [
				'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::LIMIT_MAX, 'description' => 'Сколько менеджеров показать, по умолчанию 30'],
			]],
		];
	}
	/** @return array<string, mixed> */
	private static function riskDealsTool(): array
	{
		return static::tool(self::TOOL_RISK_DEALS, 'Сделки под риском', 'Сделки, у которых AI оценил риск потери не ниже порога: ID, название, риск, причина, следующее действие, ответственный и ссылка. Только открытые сделки, доступные сотруднику в CRM, по убыванию риска, до 50 за страницу (next — смещение следующей). Для вопросов «какие сделки под угрозой», «где риск выше 70».', self::METHOD_RISK_DEALS, 'read', [
			'minRisk' => static::intSchema(0, 100, 'Порог риска, %: показать сделки с риском не ниже'),
			'categoryId' => static::intSchema(0, 2147483647, 'Только эта воронка (ID, 0 — основная)'),
			'managerId' => static::intSchema(1, 2147483647, 'Только сделки этого ответственного (ID)'),
		] + static::pagingSchema(), ['minRisk']);
	}

	/** @return array<string, mixed> */
	private static function recordAnalysisTool(): array
	{
		return static::tool(self::TOOL_RECORD_ANALYSIS, 'Анализ записи', 'Последний вердикт AI по сделке, лиду или элементу смарт-процесса и история риска: дата, риск, причина, что сделано, были ли отметки; до 50 оценок за страницу. Запись должна быть доступна сотруднику в CRM; недоступная и несуществующая выглядят одинаково. Тип — entityTypeId (сделка 2, лид 1, смарт-процесс — его ID).', self::METHOD_RECORD_ANALYSIS, 'read', static::recordSchema() + static::pagingSchema(), ['entityTypeId', 'id']);
	}

	/** @return array<string, mixed> */
	private static function analyzeNowTool(): array
	{
		return static::tool(self::TOOL_ANALYZE_NOW, 'Оценить сейчас', 'Запускает AI-анализ одной записи CRM сразу, не дожидаясь агента: это запрос к модели, поэтому перед вызовом покажите сотруднику запись и спросите подтверждение. Нужны право «Вид AI: запускать AI» и право менять запись в CRM. Возвращает прежний и новый вердикт и статус запуска. Повтор с тем же requestId анализ заново не запускает.', self::METHOD_ANALYZE_NOW, 'write', static::recordSchema() + [
			'requestId' => ['type' => 'string', 'minLength' => 1, 'maxLength' => McpQuery::REQUEST_ID_MAX, 'description' => 'Ключ запроса: новый на каждое подтверждение, тот же при повторе'],
		], ['entityTypeId', 'id', 'requestId']);
	}

	/** @return array<string, mixed> */
	private static function markRecordTool(): array
	{
		$tool = static::tool(self::TOOL_MARK_RECORD, 'Поставить отметку', 'Ставит отметку на записи CRM: «Отработано» за ответственного (role=manager) или «Риск под контролем» за старшего профиля (role=senior; нужно пояснение 15–1000 символов, оно ложится комментарием в ленту). Отметку ставит сам адресат или администратор; нужно право менять запись. Перед вызовом спросите подтверждение у сотрудника. Возвращает прежнюю и новую отметку.', self::METHOD_MARK_RECORD, 'write', static::recordSchema() + [
			'role' => ['type' => 'string', 'maxLength' => 7, 'enum' => ['manager', 'senior']],
			'reason' => ['type' => 'string', 'minLength' => 15, 'maxLength' => McpQuery::REASON_MAX, 'description' => 'Пояснение старшего, 15–1000 символов после удаления крайних пробелов'],
		], ['entityTypeId', 'id', 'role']);
		$tool['input']['allOf'] = [['if' => ['properties' => ['role' => ['const' => 'senior']]], 'then' => ['required' => ['reason']]]];

		return $tool;
	}

	/** @return array<string, mixed> */
	private static function escalationsTool(): array
	{
		return static::tool(self::TOOL_ESCALATIONS, 'Дела старшему', 'Записи CRM, по которым AI позвал старшего профиля: ссылка, риск, когда позвал, срок (сутки), состояние (open — риск не снят, done — отмечено «под контролем») и признак просрочки. Только записи, доступные сотруднику в CRM, до 50 за страницу; overdueOnly — только просроченные.', self::METHOD_ESCALATIONS, 'read', [
			'overdueOnly' => ['type' => 'boolean', 'description' => 'Только просроченные'],
		] + static::pagingSchema(), []);
	}

	/** @return array<string, mixed> */
	private static function managerDetailsTool(): array
	{
		$date = ['type' => 'string', 'format' => 'date', 'maxLength' => 10, 'description' => 'ГГГГ-ММ-ДД'];

		return static::tool(self::TOOL_MANAGER_DETAILS, 'Подробные оценки менеджера', 'Оценки работы одного менеджера за период по отдельным записям: дата, баллы 0–100, запись со ссылкой и разбор AI (что хорошо и что не так), плюс сводка (число, среднее, минимум, максимум). До 50 за страницу; только записи, доступные сотруднику в CRM. Нужны право «Статистика по всему порталу», userId, from и to.', self::METHOD_MANAGER_DETAILS, 'read', [
			'userId' => static::intSchema(1, 2147483647, 'Менеджер (ID)'),
			'from' => $date,
			'to' => $date,
		] + static::pagingSchema(), ['userId', 'from', 'to']);
	}

	/** @return array<string, mixed> */
	private static function tool(string $name, string $title, string $description, string $method, string $kind, array $properties, array $required): array
	{
		return [
			'name' => $name,
			'title' => $title,
			'description' => $description,
			'method' => $method,
			'kind' => $kind,
			'input' => ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false],
		];
	}

	/** @return array<string, mixed> */
	private static function intSchema(int $min, int $max, string $description = ''): array
	{
		return ['type' => 'integer', 'minimum' => $min, 'maximum' => $max] + ($description !== '' ? ['description' => $description] : []);
	}

	/** @return array<string, array<string, mixed>> */
	private static function recordSchema(): array
	{
		return [
			'entityTypeId' => static::intSchema(1, 2147483647, 'Тип записи: сделка 2, лид 1, смарт-процесс — его ID'),
			'id' => static::intSchema(1, 2147483647, 'ID записи'),
		];
	}

	/** @return array<string, array<string, mixed>> */
	private static function pagingSchema(): array
	{
		return [
			'offset' => static::intSchema(0, 2147483647, 'Сколько записей пропустить (next прошлой страницы)'),
			'limit' => static::intSchema(1, self::LIMIT_MAX, 'Сколько показать, по умолчанию 20'),
		];
	}

	/** @return array<string, array<string, mixed>> */
	private static function filterSchema(): array
	{
		return [
			'from' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'С даты включительно, ГГГГ-ММ-ДД. Нет — с 1-го числа текущего месяца'],
			'to' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}$', 'description' => 'По дату включительно, ГГГГ-ММ-ДД. Нет — по сегодня. За один день — from и to одинаковые'],
			'userId' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Только этот сотрудник (ID)'],
			'departmentId' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Только сотрудники отдела (ID) с подотделами'],
		];
	}

	/**
	 * Строгий разбор аргументов: негодное значение — ошибка, а не молчаливое умолчание
	 * (иначе модель ответит цифрами не за тот период).
	 *
	 * @return array{0: ?array{period: Period, userId: int, departmentId: int, limit: int}, 1: ?array{0: string, 1: string}}
	 */
	public static function parse(array $query, \DateTimeImmutable $now): array
	{
		foreach(['from', 'to'] as $key)
		{
			if(isset($query[$key]) && $query[$key] !== '' && Period::parseDate($query[$key]) === null)
			{
				return [null, ['INVALID_ARGUMENT', $key.' — дата ГГГГ-ММ-ДД, например '.$now->format('Y-m-d')]];
			}
		}
		$ints = [];
		foreach(['userId' => 0, 'departmentId' => 0, 'limit' => self::LIMIT_DEFAULT] as $key => $default)
		{
			$value = $query[$key] ?? null;
			if($value === null || $value === '')
			{
				$ints[$key] = $default;
				continue;
			}
			$id = static::positive($value);
			if($id === null)
			{
				return [null, ['INVALID_ARGUMENT', $key.' — целое больше 0 или не передавать']];
			}
			$ints[$key] = $id;
		}

		return [[
			'period' => Period::fromRequest($query['from'] ?? null, $query['to'] ?? null, $now),
			'userId' => $ints['userId'],
			'departmentId' => $ints['departmentId'],
			'limit' => min(self::LIMIT_MAX, $ints['limit']),
		], null];
	}

	/**
	 * Ответ toolsai_manager_scores: строки ManagerScores::aggregate (худшие первыми) —
	 * здесь рейтинг, лучшие первыми.
	 *
	 * @param list<array{user: int, count: int, avg: float, min: int}> $scores
	 * @param ?list<int> $userIds сотрудники отдела; null — без фильтра по отделу
	 * @param array<int, string> $names ID => имя
	 */
	public static function managerScores(array $scores, array $args, ?array $userIds, bool $truncated, array $names, string $url): array
	{
		$filter = $userIds === null ? null : array_flip($userIds);
		$scores = array_values(array_filter($scores, static fn(array $s): bool =>
			($args['userId'] <= 0 || $s['user'] === $args['userId']) && ($filter === null || isset($filter[$s['user']]))
		));
		usort($scores, static fn(array $a, array $b): int => [$b['avg'], $b['count'], $a['user']] <=> [$a['avg'], $a['count'], $b['user']]);
		$out = [];
		foreach(array_slice($scores, 0, $args['limit']) as $i => $s)
		{
			$out[] = ['rank' => $i + 1, 'userId' => $s['user'], 'name' => static::name($s['user'], $names), 'scores' => $s['count'], 'avg' => $s['avg'], 'min' => $s['min']];
		}
		$result = ['period' => ['from' => $args['period']->getFromValue(), 'to' => $args['period']->getToValue()], 'url' => $url, 'managers' => $out];
		if(count($scores) > count($out))
		{
			$result['more'] = count($scores) - count($out);
		}
		if($truncated)
		{
			$result['truncated'] = true;
			$result['note'] = 'Отчёт неполный: за период слишком много оценок, учтены последние. Сузьте период.';
		}
		elseif($scores === [])
		{
			$result['note'] = 'Оценок работы менеджеров за период нет: их ставит анализ сделок, когда он включён.';
		}

		return $result;
	}

	/** Ссылка на раздел отчёта с периодом и сотрудником. */
	public static function url(string $host, array $args): string
	{
		return $host.Links::section(Links::SECTION_MANAGERS, array_filter([
			'from' => $args['period']->getFromValue(),
			'to' => $args['period']->getToValue(),
		]));
	}

	/**
	 * ID отделов с подотделами: $parents — отдел => родитель (0 — корень).
	 *
	 * @param array<int, int> $parents
	 * @return list<int>
	 */
	public static function expandDepartment(int $department, array $parents): array
	{
		$children = [];
		foreach($parents as $id => $parent)
		{
			$children[(int)$parent][] = (int)$id;
		}
		$result = [];
		$queue = [$department];
		while($queue !== [])
		{
			$id = array_shift($queue);
			if(isset($result[$id]))
			{
				continue;
			}
			$result[$id] = true;
			array_push($queue, ...($children[$id] ?? []));
		}
		$ids = array_keys($result);
		sort($ids);

		return $ids;
	}

	/** ID сотрудников, о которых ответ (для имён). @return list<int> */
	public static function userIds(array $rows, string $key = 'user'): array
	{
		return array_values(array_unique(array_filter(array_map(static fn(array $r): int => (int)($r[$key] ?? 0), $rows))));
	}

	private static function name(int $id, array $names): string
	{
		return isset($names[$id]) ? static::text($names[$id], 80) : ($id > 0 ? '#'.$id : 'не указан');
	}

	/** Текст портала в ответ модели: одна строка, без управляющих и bidi-символов, с потолком. */
	public static function text(string $value, int $max = self::TEXT_MAX): string
	{
		$value = trim(preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $value) ?? '');

		return mb_strlen($value) > $max ? rtrim(mb_substr($value, 0, $max - 1)).'…' : $value;
	}

	private static function positive(mixed $value): ?int
	{
		if(is_int($value))
		{
			return $value > 0 ? $value : null;
		}
		if(is_string($value) && preg_match('/^[1-9]\d{0,9}$/', $value))
		{
			return (int)$value;
		}

		return null;
	}
}
