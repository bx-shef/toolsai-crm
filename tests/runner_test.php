<?php declare(strict_types=1);

/**
 * Прогон анализа (Analysis\Runner) на шве к shef.toolsai — без портала.
 *
 * Что держит:
 *
 * * остановка по лицензии и по модели: запрос к модели вернул no_license или
 *   no_model (ModelException::isStop), код остановки — license или model, причина —
 *   словами движка; записей о проверке нет; ручному прогону по ID записи, до
 *   которых не дошло, отдаются со строкой stop;
 * * лицензия кончилась посреди прогона — первая запись обработана, вторая нет;
 * * ModelException: провайдер лежит (isDown) — запись НЕ помечается
 *   проверенной, три сбоя подряд останавливают прогон; негодный ответ
 *   (не isDown) — запись помечается проверенной с ошибкой;
 * * журнал вызовов Runner сам не пишет: его ведёт LlmService внутри
 *   completeJson — Runner пишет только свои таблицы (проверка, история).
 */

$root = dirname(__DIR__);

require_once $root.'/tests/stub/autoload.php';
require_once $root.'/tests/assert.php';

use Bitrix\Main\Type\DateTime;
use Shef\ToolsAi\Public\Service\LlmResponse;
use Shef\ToolsAi\Public\Service\LlmService;
use Shef\ToolsAiCrm\Analysis\EntityType;
use Shef\ToolsAiCrm\Analysis\Model\EntityCheckTable;
use Shef\ToolsAiCrm\Analysis\Model\HistoryTable;
use Shef\ToolsAiCrm\Analysis\Runner;
use Shef\ToolsAiCrm\Container;
use Shef\ToolsAiCrm\Core\ModelException;
use Shef\ToolsAiCrm\Core\ModelInterface;
use Shef\ToolsAiCrm\Core\ModelResult;
use Shef\ToolsAiCrm\Deal\DealFacts;
use Shef\ToolsAiCrm\Deal\FactsSourceInterface;
use Shef\ToolsAiCrm\Deal\Profile;

/** Источник фактов: сделка без дел 20 дней — модель позвать стоит. */
$source = new class implements FactsSourceInterface {
	public function build(int $dealId): DealFacts
	{
		return new DealFacts(
			dealId: $dealId, title: 'Сделка '.$dealId, stage: 'Переговоры', opportunity: 1000.0, currency: 'BYN',
			daysSinceCreated: 40, daysSinceLastActivity: 20, stageRollbacks: 0, callsTotal: 2, callsIncoming: 1,
			outgoingWithoutAnswer: 0, recentNotes: ['01.09.2026, Звонок: просил скидку'], assignedById: 7,
		);
	}
};

/** Модель по сценарию: каждый вызов — следующий пункт; Throwable — бросить. */
$scriptedModel = static fn(array $script): object => new class($script) implements ModelInterface {
	public int $calls = 0;

	public function __construct(private array $script) {}

	public function getCode(): string
	{
		return 'scripted';
	}

	public function completeJson(string $system, string $user, array $schema, ?array $check = null): ModelResult
	{
		$step = $this->script[min($this->calls, count($this->script) - 1)];
		$this->calls++;
		if($step instanceof \Throwable)
		{
			throw $step;
		}

		return $step;
	}
};

/** LlmService: Runner в него не ходит — модель подставлена отдельно. */
$service = static fn(): LlmService => new LlmService();

$noLicense = static fn(): ModelException => new ModelException('Срок лицензии закончился.', 'no_license');
$noModel = static fn(): ModelException => new ModelException('Модель не подключена.', 'no_model');

$low = new ModelResult(['risk' => 10, 'needSenior' => false, 'why' => 'Всё идёт', 'nextStep' => 'Ждать'], 150, 50);
$profiles = [Profile::fromRow(['ID' => 4, 'TITLE' => 'Общий', 'IS_ENABLED' => 'Y', 'IDLE_DAYS' => '3', 'CATEGORY_ID' => '-1'])];
$written = static fn(string $table): array => \Bitrix\Main\ORM\Data\DataManager::$written[$table] ?? [];

$run = static function(array $ids, ModelInterface $model, LlmService $service, bool $checkDue = true) use ($source, $profiles): array
{
	\Bitrix\Main\ORM\Data\DataManager::$written = [];
	Container::override(null, $service, $model, $source);
	$runner = new Runner(EntityType::deal());
	$report = $runner->process($ids, $profiles, 50, $checkDue);

	return [$runner, $report];
};

Check::group('остановка по лицензии');

$model = $scriptedModel([$noLicense()]);
[$runner, $report] = $run([1, 2], $model, $service());
Check::same('код license, причина — словами движка', [$runner->stopped, $runner->stopCode, $runner->stopReason], [true, Runner::STOP_LICENSE, 'Срок лицензии закончился.']);
Check::same('запись не анализировалась и не отмечена: ни проверки, ни истории', [$runner->analyzed, $written(EntityCheckTable::class), $written(HistoryTable::class), $report], [0, [], [], []]);

$model = $scriptedModel([$noLicense()]);
[$runner, $report] = $run([1, 2], $model, $service(), false);
Check::same('ручной прогон по ID: записи, до которых не дошло, — со строкой stop', [array_keys($report), $report[1]['stop'], $report[2]['stop'], $report[1]['error']], [[1, 2], Runner::STOP_LICENSE, Runner::STOP_LICENSE, 'прогон остановлен: Срок лицензии закончился.']);

$model = $scriptedModel([$low, $noLicense()]);
[$runner, $report] = $run([1, 2, 3], $model, $service(), false);
Check::same('лицензия кончилась посреди прогона: первая запись сделана, остальные — stop license', [$model->calls, $runner->analyzed, $runner->stopCode, isset($report[1]['stop']), $report[2]['stop'] ?? null, $report[3]['stop'] ?? null], [2, 1, Runner::STOP_LICENSE, false, Runner::STOP_LICENSE, Runner::STOP_LICENSE]);

Check::group('остановка: нет модели');

$model = $scriptedModel([$noModel()]);
[$runner, $report] = $run([1, 2], $model, $service(), false);
Check::same('код model, причина — словами движка, модель звали один раз', [$runner->stopCode, $runner->stopReason, $model->calls, $report[2]['stop']], [Runner::STOP_MODEL, 'Модель не подключена.', 1, Runner::STOP_MODEL]);

$model = $scriptedModel([new ModelException('', 'no_model')]);
[$runner] = $run([1], $model, $service());
Check::same('движок отказал без текста — запасная причина', $runner->stopReason, Runner::NO_MODEL_REASON);

Check::group('успех: журнал вызовов Runner не пишет');

$model = $scriptedModel([$low]);
$llm = $service();
[$runner, $report] = $run([1], $model, $llm);
Check::same('вердикт в отчёте', [$report[1]['risk'], $report[1]['skipped'], $runner->analyzed, $runner->stopped], [10, false, 1, false]);
$checks = $written(EntityCheckTable::class);
Check::same('строка проверки записана, ошибки нет', [count($checks), $checks[0]['fields']['RISK'] ?? null, $checks[0]['fields']['SKIPPED'] ?? null, $report[1]['error']], [1, 10, 'N', '']);
$history = $written(HistoryTable::class);
Check::same('строка истории записана, цены в ней нет', [count($history), array_key_exists('COST_MICRO', $history[0]['fields'])], [1, false]);
Check::same('пишет только свои таблицы: проверка и история', array_keys(\Bitrix\Main\ORM\Data\DataManager::$written), [EntityCheckTable::class, HistoryTable::class]);
Check::same('в LlmService Runner не ходит', $llm->calls, []);

Check::group('ModelException: провайдер лежит (isDown)');

foreach(['provider_timeout', 'provider_unavailable', 'provider_rate_limit', 'no_model', 'no_license'] as $code)
{
	Check::same('isDown: '.$code, (new ModelException('x', $code))->isDown(), true);
}
Check::same('не isDown: provider_bad_response, пустой код', [(new ModelException('x', 'provider_bad_response'))->isDown(), (new ModelException('x'))->isDown()], [false, false]);

$model = $scriptedModel([new ModelException('Сервер не отвечает', 'provider_timeout')]);
[$runner, $report] = $run([1], $model, $service());
Check::same('запись не помечается проверенной: ни проверки, ни истории', [$written(EntityCheckTable::class), $written(HistoryTable::class)], [[], []]);
Check::same('в отчёте — ошибка, запрос засчитан', [$report[1]['error'], $report[1]['action'], $runner->analyzed, $runner->stopped], ['Сервер не отвечает', 'ошибка', 1, false]);

$model = $scriptedModel([new ModelException('Сервер не отвечает', 'provider_unavailable')]);
[$runner, $report] = $run([1, 2, 3, 4, 5], $model, $service(), false);
Check::same('три сбоя подряд — остановка с кодом provider, четвёртую не пробуем', [$model->calls, $runner->stopped, $runner->stopCode, $runner->stopReason], [Runner::PROVIDER_ERRORS_MAX, true, Runner::STOP_PROVIDER, 'провайдер не отвечает 3 раза подряд']);
Check::same('ручной прогон: записи 4 и 5 — со stop provider', [$report[4]['stop'], $report[5]['stop'], isset($report[1]['stop'])], [Runner::STOP_PROVIDER, Runner::STOP_PROVIDER, false]);

$model = $scriptedModel([new ModelException('У провайдера модели нет денег на счёте', 'provider_billing')]);
[$runner, $report] = $run([1, 2, 3, 4, 5], $model, $service(), false);
Check::same('нет денег у провайдера — остановка с понятной причиной, записи не проверены', [$runner->stopped, $runner->stopCode, $runner->stopReason], [true, Runner::STOP_PROVIDER, 'у провайдера модели нет денег на счёте — проверка продолжится после пополнения баланса']);

$model = $scriptedModel([
	new ModelException('x', 'provider_timeout'), new ModelException('x', 'provider_timeout'), $low,
	new ModelException('x', 'provider_timeout'), new ModelException('x', 'provider_timeout'), new ModelException('x', 'provider_timeout'),
]);
[$runner] = $run([1, 2, 3, 4, 5, 6, 7, 8], $model, $service());
Check::same('успех сбрасывает счётчик подряд: остановка после трёх новых сбоев', [$model->calls, $runner->stopCode], [6, Runner::STOP_PROVIDER]);

Check::group('ModelException: негодный ответ (не isDown)');

$model = $scriptedModel([new ModelException('Ответ без поля risk', 'provider_bad_response', 40)]);
[$runner, $report] = $run([1], $model, $service());
$checks = $written(EntityCheckTable::class);
Check::same('запись помечается проверенной с ошибкой (иначе падала бы каждый прогон)', [count($checks), $checks[0]['fields']['SKIPPED'] ?? null, $checks[0]['fields']['ACTION'] ?? null, $checks[0]['fields']['WHY'] ?? null], [1, 'Y', 'ошибка модели', 'Ошибка модели: Ответ без поля risk']);
Check::same('CHECKED_AT — дата', ($checks[0]['fields']['CHECKED_AT'] ?? null) instanceof DateTime, true);
Check::same('негодный ответ — ошибка в отчёте, запрос засчитан', [$report[1]['error'], $runner->analyzed], ['Ответ без поля risk', 1]);
Check::same('счётчик провайдера не растёт: прогон не останавливается', [$runner->stopped], [false]);

$model = $scriptedModel([new ModelException('Ответ без поля risk', 'provider_bad_response')]);
[$runner] = $run([1, 2, 3, 4, 5], $model, $service());
Check::same('пять негодных ответов подряд — все пять записей отмечены, остановки нет', [$model->calls, count($written(EntityCheckTable::class)), $runner->stopped], [5, 5, false]);

Check::group('Сбой не модели (CRM)');

$model = $scriptedModel([$low]);
Container::override(null, $service(), $model, new class implements FactsSourceInterface {
	public function build(int $dealId): DealFacts { throw new \RuntimeException('Сделка не найдена'); }
});
\Bitrix\Main\ORM\Data\DataManager::$written = [];
$runner = new Runner(EntityType::deal());
$report = $runner->process([9], $profiles, 50, true);
$checks = $written(EntityCheckTable::class);
Check::same('записи нет — отмечается проверенной с ошибкой, модель не звали', [$model->calls, $report[9]['error'], $checks[0]['fields']['WHY'] ?? null, $checks[0]['fields']['SKIPPED'] ?? null], [0, 'Сделка не найдена', 'Ошибка: Сделка не найдена', 'Y']);
Container::override();

Check::finish();
