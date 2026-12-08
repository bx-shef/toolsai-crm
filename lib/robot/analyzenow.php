<?php declare(strict_types=1);

namespace Shef\ToolsAiCrm\Robot;

use Shef\ToolsAiCrm\Agent\AnalysisAgent;
use Shef\ToolsAiCrm\Analysis\CheckStore;
use Shef\ToolsAiCrm\Analysis\EntityType;
use Shef\ToolsAiCrm\Analysis\EntityTypes;
use Shef\ToolsAiCrm\Container;

/**
 * Робот «AI: оценить сейчас» (1.29.0, #73): анализ записи сразу, не дожидаясь
 * агента. Тот же путь, что ручной прогон по ID (AnalysisAgent::process с
 * $onlyIds): профиль, модель, журнал вызовов, шкала (дела,
 * комментарии), поля «AI: …» — всё как у агента. Под той же блокировкой
 * типа: робот рядом с агентом не анализирует одну запись дважды.
 *
 * Робот запускается при каждом вызове из процесса, без паузы между
 * запусками: сколько раз и когда его вызывать, решает процесс. Отказы —
 * нет лицензии или модели (их сообщает запрос к модели), блокировка,
 * профиль; у каждого своя причина (reason) и своё сообщение (#506).
 */
final class AnalyzeNow
{
	public const DONE = 'done';
	public const SKIPPED = 'skipped';
	public const BUSY = 'busy';
	public const OFF = 'off';
	public const ERROR = 'error';

	/** Причины отказа (reason): по ним итог «Оценить запись» пишет, что мешает */
	public const REASON_UNSUPPORTED = 'unsupported';
	public const REASON_LICENSE = 'license';
	public const REASON_MODEL = 'noModel';
	public const REASON_PROFILE = 'noProfile';
	public const REASON_BUSY = 'busy';

	/**
	 * @return array{status: string, reason: string, risk: ?int, why: string, nextStep: string, action: string, message: string}
	 */
	public static function run(int $entityTypeId, int $id): array
	{
		return self::runWith(
			$entityTypeId,
			$id,
			static fn(): ?array => AnalysisAgent::runLocked($entityTypeId, static fn(): array => AnalysisAgent::process($entityTypeId, [$id])),
			static fn(EntityType $type): array => CheckStore::get($type, $id) ?? [],
		);
	}

	/**
	 * Тот же запуск с подставными зависимостями — robot_test.php.
	 *
	 * @param \Closure(): ?array $analyze отчёт агента по записям или null — занято
	 * @param \Closure(EntityType): array $check строка проверки записи
	 * @return array{status: string, reason: string, risk: ?int, why: string, nextStep: string, action: string, message: string}
	 */
	public static function runWith(int $entityTypeId, int $id, \Closure $analyze, \Closure $check): array
	{
		$result = static fn(string $status, string $message, array $extra = []): array => $extra + [
			'status' => $status, 'reason' => '', 'risk' => null, 'why' => '', 'nextStep' => '', 'action' => '', 'message' => $message,
		];

		$type = EntityTypes::get($entityTypeId);
		if($type === null || $id <= 0)
		{
			return $result(self::OFF, 'Анализ этого типа записей модулем не поддерживается.', ['reason' => self::REASON_UNSUPPORTED]);
		}
		$report = $analyze();
		if($report === null)
		{
			return $result(self::BUSY, 'Сейчас идёт прогон агента анализа — попробуйте позже.', ['reason' => self::REASON_BUSY]);
		}
		$row = $report[$id] ?? null;
		if($row === null)
		{
			return $result(self::OFF, 'Нет включённого профиля анализа для этой записи.', ['reason' => self::REASON_PROFILE]);
		}
		// Запрос к модели ответил «нет лицензии» или «нет модели»: запись не анализировалась,
		// причина — словами shef.toolsai (в error строки Runner с stop)
		$stop = (string)($row['stop'] ?? '');
		if($stop === \Shef\ToolsAiCrm\Analysis\Runner::STOP_LICENSE || $stop === \Shef\ToolsAiCrm\Analysis\Runner::STOP_MODEL)
		{
			$why = trim((string)preg_replace('/^прогон остановлен:\s*/u', '', (string)($row['error'] ?? '')));

			return $stop === \Shef\ToolsAiCrm\Analysis\Runner::STOP_LICENSE
				? $result(self::OFF, 'Анализ не запущен: '.($why ?: 'нет действующей лицензии shef.toolsai.'), ['reason' => self::REASON_LICENSE])
				: $result(self::OFF, 'Анализ не запущен: '.($why ?: 'в shef.toolsai не подключена модель.'), ['reason' => self::REASON_MODEL]);
		}
		if(($row['error'] ?? '') !== '')
		{
			return $result(self::ERROR, 'Ошибка анализа: '.$row['error']);
		}

		return $result(
			!empty($row['skipped']) ? self::SKIPPED : self::DONE,
			!empty($row['skipped']) ? 'Анализ пропущен: '.(string)($row['action'] ?? '') : 'Риск '.(int)$row['risk'].'%. '.(string)($row['action'] ?? ''),
			self::fromCheck($check($type)) + ['action' => (string)($row['action'] ?? '')]
		);
	}

	/** Последний вердикт записи из строки проверки. */
	private static function fromCheck(array $check): array
	{
		return [
			'risk' => isset($check['RISK']) && ($check['SKIPPED'] ?? 'N') !== 'Y' ? (int)$check['RISK'] : null,
			'why' => (string)($check['WHY'] ?? ''),
			'nextStep' => (string)($check['NEXT_STEP'] ?? ''),
		];
	}
}
