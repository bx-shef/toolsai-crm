<?php declare(strict_types=1);

namespace Shef\ToolsAiCrm\Deal\Field;

use Shef\ToolsAiCrm\Analysis\CrmWrite;
use Shef\ToolsAiCrm\Analysis\EntityFields;
use Shef\ToolsAiCrm\Analysis\EntityType;

/**
 * Постановка отметки «Риск под контролем» / «Отработано» — общий путь кнопки в
 * карточке (Controller\DealFlag) и инструмента MCP toolsai_mark_record.
 *
 * Права — по AckValue::markValue (адресат отмечает за себя, администратор —
 * любую роль), пояснение старшего — комментарием в ленту ДО отметки (нет
 * комментария — нет отметки), запись — Analysis\EntityFields::write().
 */
final class AckMark
{
	public const ERROR_FORBIDDEN = 'forbidden';
	public const ERROR_REASON = 'reason';
	public const ERROR_COMMENT = 'comment';
	public const ERROR_WRITE = 'write';

	/**
	 * @return array{error: ?string, code: string, value: ?string}
	 */
	public static function apply(EntityType $type, int $id, string $role, int $userId, bool $isAdmin, string $reason): array
	{
		[$assigned, $senior] = AckType::getAddressees($id, $type->entityTypeId);
		$value = AckValue::markValue($role, $userId, $assigned, $senior, $isAdmin, time());
		if($value === null)
		{
			return static::fail(self::ERROR_FORBIDDEN, 'Отметку ставит только '.($role === AckValue::ROLE_SENIOR ? 'старший профиля анализа' : 'ответственный'));
		}

		$reasonError = AckValue::reasonError($role, $reason);
		if($reasonError !== null)
		{
			return static::fail(self::ERROR_REASON, $reasonError);
		}
		$byAdmin = (bool)(AckValue::parse($value)['byAdmin'] ?? false);
		if($role === AckValue::ROLE_SENIOR && !static::addComment($type->entityTypeId, $id, $userId, AckValue::reasonComment(AckType::getUserName($userId), $reason, $byAdmin)))
		{
			return static::fail(self::ERROR_COMMENT, 'Не удалось записать пояснение в ленту — отметка не поставлена');
		}

		$code = EntityFields::ackCode($role);
		if(!EntityFields::write($type, $id, [$code => $value, EntityFields::DONE_FLAGS[$code] => EntityFields::doneFlag($value)], null, CrmWrite::SOURCE_FLAG))
		{
			return static::fail(self::ERROR_WRITE, 'Не удалось записать отметку');
		}

		return ['error' => null, 'code' => '', 'value' => $value];
	}

	/** Текущее значение поля отметки записи или null — записи или поля нет. */
	public static function current(EntityType $type, int $id, string $role): ?string
	{
		try
		{
			$item = \Bitrix\Crm\Service\Container::getInstance()->getFactory($type->entityTypeId)?->getItem($id);
			$code = EntityFields::ackCode($role);
			$value = $item !== null && $item->hasField($code) ? $item->get($code) : null;
		}
		catch(\Throwable)
		{
			return null;
		}

		return is_string($value) ? $value : null;
	}

	private static function fail(string $code, string $message): array
	{
		return ['error' => $message, 'code' => $code, 'value' => null];
	}

	private static function addComment(int $entityTypeId, int $id, int $authorId, string $text): bool
	{
		if(!class_exists(\Bitrix\Crm\Timeline\CommentEntry::class))
		{
			return false;
		}
		try
		{
			return (int)\Bitrix\Crm\Timeline\CommentEntry::create([
				'TEXT' => $text,
				'AUTHOR_ID' => $authorId,
				'BINDINGS' => [['ENTITY_TYPE_ID' => $entityTypeId, 'ENTITY_ID' => $id]],
			]) > 0;
		}
		catch(\Throwable)
		{
			return false;
		}
	}
}
