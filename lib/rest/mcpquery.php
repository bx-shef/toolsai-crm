<?php declare(strict_types=1);

namespace Shef\ToolsAiCrm\Rest;

/**
 * Разбор аргументов и вспомогательные ответы шести инструментов MCP: сделки под риском,
 * анализ записи, «оценить сейчас», отметка, дела старшему, подробные оценки менеджера.
 * Чистый класс: данные и права даёт Integration\Rest\Service, проверки — tests/mcp_test.php.
 *
 * Разбор строгий: негодное значение — ошибка INVALID_ARGUMENT, а не молчаливое умолчание.
 * Списки: items, next (смещение или null), total доступных строк, до 50 строк и
 * RESPONSE_MAX знаков (при сокращении — truncated).
 */
final class McpQuery
{
	public const LIMIT_DEFAULT = 20;
	public const LIMIT_MAX = 50;
	public const INT_MAX = 2147483647;
	/** Потолок ответа списка, знаков (сервер MCP режет на 24 000). */
	public const RESPONSE_MAX = 20000;
	public const REQUEST_ID_MAX = 64;
	public const REASON_MAX = 1000;
	public const TEXT_LONG = 500;

	/** @return array{0: ?array, 1: ?array{0: string, 1: string}} */
	public static function riskDeals(array $q): array
	{
		return static::collect([
			'minRisk' => static::int($q, 'minRisk', null, 0, 100),
			'categoryId' => static::int($q, 'categoryId', -1, 0, self::INT_MAX),
			'managerId' => static::int($q, 'managerId', 0, 1, self::INT_MAX),
		] + static::paging($q));
	}

	/** @return array{0: ?array, 1: ?array{0: string, 1: string}} */
	public static function recordAnalysis(array $q): array
	{
		return static::collect(static::record($q) + static::paging($q));
	}

	/** @return array{0: ?array, 1: ?array{0: string, 1: string}} */
	public static function analyzeNow(array $q): array
	{
		return static::collect(static::record($q) + ['requestId' => static::requestId($q)]);
	}

	/** @return array{0: ?array, 1: ?array{0: string, 1: string}} */
	public static function markRecord(array $q): array
	{
		$role = $q['role'] ?? null;
		$reason = $q['reason'] ?? '';
		if($role !== 'manager' && $role !== 'senior')
		{
			return [null, ['INVALID_ARGUMENT', 'role — manager или senior']];
		}
		if(!is_string($reason) && $reason !== null)
		{
			return [null, ['INVALID_ARGUMENT', 'reason — строка']];
		}
		$reason = trim((string)$reason);
		if(mb_strlen($reason) > self::REASON_MAX)
		{
			return [null, ['INVALID_ARGUMENT', 'reason — не длиннее '.self::REASON_MAX.' символов']];
		}

		// Старший снимает риск только с пояснением (AckValue::reasonError), менеджеру оно не нужно
		$error = \Shef\ToolsAiCrm\Deal\Field\AckValue::reasonError($role, $reason);
		if($error !== null)
		{
			return [null, ['INVALID_ARGUMENT', $error]];
		}

		return static::collect(static::record($q) + ['role' => $role, 'reason' => $role === 'senior' ? $reason : '']);
	}

	/** @return array{0: ?array, 1: ?array{0: string, 1: string}} */
	public static function escalations(array $q): array
	{
		$overdue = $q['overdueOnly'] ?? false;
		if(is_string($overdue))
		{
			$overdue = ['true' => true, 'Y' => true, '1' => true, 'false' => false, 'N' => false, '0' => false, '' => false][$overdue] ?? $overdue;
		}
		if(!is_bool($overdue) && $overdue !== null)
		{
			return [null, ['INVALID_ARGUMENT', 'overdueOnly — true или false']];
		}

		return static::collect(['overdueOnly' => (bool)$overdue] + static::paging($q));
	}

	/** @return array{0: ?array, 1: ?array{0: string, 1: string}} */
	public static function managerDetails(array $q): array
	{
		$user = static::int($q, 'userId', null, 1, self::INT_MAX);
		foreach(['from', 'to'] as $key)
		{
			if(Period::parseDate($q[$key] ?? null) === null)
			{
				return [null, ['INVALID_ARGUMENT', $key.' — обязательная дата ГГГГ-ММ-ДД']];
			}
		}

		return static::collect(['userId' => $user, 'period' => Period::fromRequest($q['from'], $q['to'], new \DateTimeImmutable())] + static::paging($q));
	}

	/**
	 * Ответ списка: страница, next, total; усечение по размеру — truncated.
	 *
	 * @param list<array> $rows все доступные строки по порядку
	 * @return array{items: list<array>, next: ?int, total: int, truncated?: bool}
	 */
	public static function page(array $rows, int $offset, int $limit): array
	{
		$rows = array_values($rows);

		return static::pageOf(array_slice($rows, $offset, $limit), $offset, count($rows));
	}

	/**
	 * Страница уже нарезана: сократить по размеру, next и total.
	 *
	 * @param list<array> $items
	 */
	public static function pageOf(array $items, int $offset, int $total): array
	{
		$truncated = false;
		while($items !== [] && strlen((string)json_encode($items, JSON_UNESCAPED_UNICODE)) > self::RESPONSE_MAX)
		{
			array_pop($items);
			$truncated = true;
		}
		// Ни одна строка не влезла — следующая страница с того же места не поможет: идём дальше
		$next = $offset + count($items) < $total ? $offset + max(1, count($items)) : null;
		$result = ['items' => $items, 'next' => $next, 'total' => $total];
		if($truncated)
		{
			$result['truncated'] = true;
		}

		return $result;
	}

	/** Время для модели: ISO 8601; нет — null. */
	public static function time(?int $timestamp): ?string
	{
		return $timestamp !== null && $timestamp > 0 ? date(DATE_ATOM, $timestamp) : null;
	}

	/**
	 * Срок дела старшему и признак просрочки: срок — через DEADLINE_HOURS после эскалации,
	 * просрочено — срок прошёл, а отметка «под контролем» не стоит.
	 *
	 * @return array{deadline: int, state: string, overdue: bool}
	 */
	public static function deadline(int $escalatedAt, bool $done, int $now): array
	{
		$deadline = $escalatedAt + \Shef\ToolsAiCrm\Deal\Escalation::DEADLINE_HOURS * 3600;

		return ['deadline' => $deadline, 'state' => $done ? 'done' : 'open', 'overdue' => !$done && $now > $deadline];
	}

	/**
	 * Сводка оценок менеджера: число, среднее, минимум, максимум.
	 *
	 * @param list<int> $scores
	 */
	public static function summary(array $scores): array
	{
		if($scores === [])
		{
			return ['count' => 0];
		}

		return ['count' => count($scores), 'avg' => round(array_sum($scores) / count($scores), 1), 'min' => min($scores), 'max' => max($scores)];
	}

	/**
	 * Оценка из истории (EXTRA, JSON): баллы 0–100 и текст «что хорошо и что не так».
	 *
	 * @return array{score: int, review: string}|null
	 */
	public static function score(mixed $extra): ?array
	{
		$data = json_decode((string)$extra, true);
		$score = is_array($data) ? ($data['managerScore'] ?? null) : null;
		if(!is_int($score) || $score < 0 || $score > 100)
		{
			return null;
		}

		return ['score' => $score, 'review' => McpTools::text((string)($data['managerReview'] ?? ''), self::TEXT_LONG)];
	}

	private static function record(array $q): array
	{
		return [
			'entityTypeId' => static::int($q, 'entityTypeId', null, 1, self::INT_MAX),
			'id' => static::int($q, 'id', null, 1, self::INT_MAX),
		];
	}

	private static function paging(array $q): array
	{
		return [
			'offset' => static::int($q, 'offset', 0, 0, self::INT_MAX),
			'limit' => static::int($q, 'limit', self::LIMIT_DEFAULT, 1, self::LIMIT_MAX),
		];
	}

	/** @return string|array{0: string} */
	private static function requestId(array $q): string|array
	{
		$value = $q['requestId'] ?? null;
		if(!is_string($value) || trim($value) === '' || mb_strlen($value) > self::REQUEST_ID_MAX || preg_match('/[\p{Cc}\p{Cf}]/u', $value))
		{
			return ['requestId — непустая строка до '.self::REQUEST_ID_MAX.' знаков без управляющих символов'];
		}

		return trim($value);
	}

	/**
	 * Целое (строка-число допустима); не передан — $default, null — обязателен.
	 * Ошибка — одноэлементный массив с текстом.
	 *
	 * @return int|array{0: string}
	 */
	private static function int(array $q, string $key, ?int $default, int $min, int $max): int|array
	{
		$value = $q[$key] ?? null;
		if($value === null || $value === '')
		{
			return $default ?? [$key.' — обязательное целое от '.$min.' до '.$max];
		}
		if(is_string($value) && preg_match('/^(0|[1-9]\d{0,9})$/', $value))
		{
			$value = (int)$value;
		}
		if(!is_int($value) || $value < $min || $value > $max)
		{
			return [$key.' — целое от '.$min.' до '.$max.' или не передавать'];
		}

		return $value;
	}

	/** Первая ошибка — INVALID_ARGUMENT; иначе аргументы. */
	private static function collect(array $args): array
	{
		foreach($args as $value)
		{
			if(is_array($value) && count($value) === 1 && isset($value[0]) && is_string($value[0]))
			{
				return [null, ['INVALID_ARGUMENT', $value[0]]];
			}
		}

		return [$args, null];
	}
}
