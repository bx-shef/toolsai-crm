<?php declare(strict_types=1);

namespace Shef\ToolsAiCrm\Core;

/**
 * Модель не ответила или ответ негоден. Журнал вызовов уже ведёт shef.toolsai
 * (LlmService), здесь — только причина отказа.
 */
final class ModelException extends \RuntimeException
{
	/** Коды, при которых виноват провайдер, модель или лицензия, а не запись CRM. */
	public const DOWN_CODES = [
		'provider_unavailable', 'provider_timeout', 'provider_rate_limit', 'provider_auth',
		// у провайдера кончились деньги: shef.toolsai 1.100.0 ставит его на паузу (bx-shef/toolsai#807)
		'provider_billing',
		'no_model', 'no_license', 'internal_error',
	];

	/** Коды, при которых дальше идти бессмысленно: нет лицензии или модели. */
	public const STOP_CODES = ['no_model', 'no_license'];

	public function __construct(
		string $message,
		/** Код провайдера (provider_timeout и т. п.) или LlmService::ERROR_*. */
		public readonly string $errorCode = '',
		public readonly int $spentUnits = 0,
	)
	{
		parent::__construct($message);
	}

	/** Нет лицензии или модели — прогон нужно остановить. */
	public function isStop(): bool
	{
		return in_array($this->errorCode, self::STOP_CODES, true);
	}

	public function isDown(): bool
	{
		return in_array($this->errorCode, self::DOWN_CODES, true);
	}
}
