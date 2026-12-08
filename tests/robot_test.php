<?php declare(strict_types=1);

/**
 * Робот «AI: оценить сейчас» (1.29.0, #73) — без ядра.
 *
 * Что держит: запуск при каждом вызове без паузы, отказ без лицензии и без модели; описание робота — для сделок,
 * лидов и смарт-процессов, тип robot_activity, возвращает риск, почему,
 * что сделать и итог; класс и файл совпадают с именем каталога (так ядро
 * ищет действие).
 */

$root = dirname(__DIR__);

require_once $root.'/tests/stub/autoload.php';
require_once $root.'/tests/assert.php';

use Shef\ToolsAiCrm\Main\Constants;
use Shef\ToolsAiCrm\Robot\AnalyzeNow;

Check::group('запуск при каждом вызове');
// Робот запускается каждый раз, когда его вызывает процесс: паузы между
// запусками нет, частоту задаёт процесс.
$deal = \Shef\ToolsAiCrm\Analysis\EntityType::DEAL;
$calls = 0;
$analyze = static function() use (&$calls): array { $calls++; return [5 => ['risk' => 40, 'action' => 'ok']]; };
$fresh = static fn(): array => ['CHECKED_AT' => new \Bitrix\Main\Type\DateTime(), 'RISK' => 40, 'SKIPPED' => 'N', 'WHY' => 'w', 'NEXT_STEP' => 'n'];
$first = AnalyzeNow::runWith($deal, 5, $analyze, $fresh);
$second = AnalyzeNow::runWith($deal, 5, $analyze, $fresh);
Check::same('два вызова подряд — два анализа', $calls, 2);
Check::same('второй вызов — анализ, не пропуск', [$first['status'], $second['status']], [AnalyzeNow::DONE, AnalyzeNow::DONE]);
Check::same('итог — из строки проверки', [$second['risk'], $second['why'], $second['nextStep']], [40, 'w', 'n']);
Check::same('занято агентом', AnalyzeNow::runWith($deal, 5, static fn(): ?array => null, $fresh)['status'], AnalyzeNow::BUSY);

// #506: у каждого отказа своя причина; нет лицензии и нет модели приходят строкой Runner с stop
$stopped = static fn(string $code, string $text): \Closure => static fn(): array => [5 => ['risk' => 0, 'skipped' => false, 'error' => 'прогон остановлен: '.$text, 'stop' => $code, 'action' => '']];
$lic = AnalyzeNow::runWith($deal, 5, $stopped(\Shef\ToolsAiCrm\Analysis\Runner::STOP_LICENSE, 'срок закончился'), $fresh);
Check::same('нет лицензии — off, причина license, текст движка', [$lic['status'], $lic['reason'], $lic['message']], [AnalyzeNow::OFF, AnalyzeNow::REASON_LICENSE, 'Анализ не запущен: срок закончился']);
$mod = AnalyzeNow::runWith($deal, 5, $stopped(\Shef\ToolsAiCrm\Analysis\Runner::STOP_MODEL, 'модель не подключена'), $fresh);
Check::same('нет модели — off, причина noModel, текст движка', [$mod['status'], $mod['reason'], $mod['message']], [AnalyzeNow::OFF, AnalyzeNow::REASON_MODEL, 'Анализ не запущен: модель не подключена']);
$lateProv = AnalyzeNow::runWith($deal, 5, $stopped(\Shef\ToolsAiCrm\Analysis\Runner::STOP_PROVIDER, 'x'), $fresh);
Check::same('провайдер не отвечает — ошибка с причиной', [$lateProv['status'], $lateProv['message']], [AnalyzeNow::ERROR, 'Ошибка анализа: прогон остановлен: x']);
$prof = AnalyzeNow::runWith($deal, 5, static fn(): array => [], $fresh);
Check::same('нет строки — нет профиля', [$prof['status'], $prof['reason'], $prof['message']], [AnalyzeNow::OFF, AnalyzeNow::REASON_PROFILE, 'Нет включённого профиля анализа для этой записи.']);
Check::same('занято — причина busy', AnalyzeNow::runWith($deal, 5, static fn(): ?array => null, $fresh)['reason'], AnalyzeNow::REASON_BUSY);
Check::same('паузы между запусками в коде нет', class_exists('Shef\ToolsAi\Robot\Throttle'), false);
// Боевой run() — только передача в runWith(), без своих проверок
$an = (string)file_get_contents($root.'/lib/robot/analyzenow.php');
Check::same('run() — сразу runWith()', (bool)preg_match('/function run\(int \$entityTypeId, int \$id\): array\s*\{\s*return self::runWith\(/', $an), true);
// Действия роботов: от входа в try до вызова — ни одного выхода и пропуска
foreach(['analyze' => 'AnalyzeNow::run('] as $dir => $call)
{
	$src = (string)file_get_contents($root.'/activities/'.$dir.'/shtoolsai'.$dir.'activity.php');
	$ok = preg_match('/\btry\s*\{(.*?)'.preg_quote($call, '/').'/s', $src, $m) === 1;
	Check::same($dir.': вызов в try без return и if до него', [$ok, $ok && str_contains($m[1], 'return'), $ok && str_contains($m[1], 'if(')], [true, false, false]);
}

Check::group('описание робота');
define('B_PROLOG_INCLUDED', true);
$arActivityDescription = null;
require $root.'/activities/analyze/.description.php';
Check::same('робот', in_array('robot_activity', $arActivityDescription['TYPE'], true), true);
Check::same('возвращает', array_keys($arActivityDescription['RETURN']), ['Risk', 'Why', 'NextStep', 'Status']);
Check::same('документы', array_column($arActivityDescription['FILTER']['INCLUDE'], 1), ['CCrmDocumentDeal', 'CCrmDocumentLead', 'Bitrix\\Crm\\Integration\\BizProc\\Document\\Dynamic']);
$dir = basename(Constants::ROBOT_ANALYZE_DIR);
Check::same('каталог = класс без CBP в нижнем регистре', strtolower($arActivityDescription['CLASS']), $dir);
Check::same('файл класса — по имени каталога', is_file($root.Constants::ROBOT_ANALYZE_MODULE_DIR.'/'.$dir.'.php'), true);
Check::same('класс в файле', str_contains((string)file_get_contents($root.Constants::ROBOT_ANALYZE_MODULE_DIR.'/'.$dir.'.php'), 'class CBP'.$arActivityDescription['CLASS'].' extends CBPActivity'), true);



Check::finish();
