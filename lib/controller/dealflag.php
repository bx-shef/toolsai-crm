<?php declare(strict_types=1);

namespace Shef\ToolsAiCrm\Controller;

use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Shef\ToolsAiCrm\Deal\Field\AckMark;
use Shef\ToolsAiCrm\Deal\Field\AckType;
use Shef\ToolsAiCrm\Deal\Field\AckValue;
use Shef\ToolsAiCrm\Analysis\EntityType;
use Shef\ToolsAiCrm\Analysis\EntityTypes;

/**
 * Кнопки «Риск под контролем» / «Отработано» в карточке сделки (AckType).
 *
 *   BX.ajax.runAction('shef:toolsaicrm.dealflag.mark', {data: {dealId, role}})
 *
 * Только POST, авторизованный пользователь, sessid (ActionFilter\Csrf).
 * Права проверяются заново по базе: адресат — ответственный (manager) или
 * старший профиля сделки (senior); администратор портала — любая отметка,
 * записывается его ID с пометкой «за адресата» (AckValue::markValue). Запись — Analysis\EntityFields::write() → CrmWrite
 * (роботы и БП — по DEAL_crmevents).
 *
 * С 1.9.0 — и лиды, и смарт-процессы: entityTypeId (по умолчанию сделка —
 * прежние кнопки 1.8.x шлют без него). Запись — Analysis\EntityFields::write().
 */
class DealFlag extends Controller
{
	public function configureActions(): array
	{
		return [
			'mark' => [
				'prefilters' => [
					new ActionFilter\Authentication(),
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
					new ActionFilter\Csrf(),
				],
			],
		];
	}

	public function markAction(int $dealId, string $role, int $entityTypeId = EntityType::DEAL, string $reason = ''): ?array
	{
		$role = AckValue::role($role);
		$userId = (int)$this->getCurrentUser()?->getId();
		$type = EntityTypes::get($entityTypeId);
		if($role === null || $dealId <= 0 || $type === null)
		{
			$this->addError(new Error('Неверный запрос'));

			return null;
		}

		// Права, пояснение старшего (комментарием в ленту) и запись — AckMark, общий путь с MCP
		$result = AckMark::apply($type, $dealId, $role, $userId, (bool)$this->getCurrentUser()?->isAdmin(), $reason);
		if($result['error'] !== null)
		{
			$this->addError(new Error($result['error']));

			return null;
		}

		$mark = AckValue::parse($result['value']);
		$at = (int)($mark['at'] ?? time());

		return ['html' => AckType::buildHtml($role, $dealId, AckValue::VIEW_DONE, AckType::getUserName($userId), $at, (bool)($mark['byAdmin'] ?? false), $entityTypeId)];
	}
}
