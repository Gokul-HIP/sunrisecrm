<?php
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

$_SERVER['HTTP_HOST'] = '127.0.0.1';
$_SERVER['SERVER_NAME'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/index.php';

define('ENVIRONMENT', 'development');
define('FCPATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);
require FCPATH . 'app/Config/Paths.php';
$paths = new Config\Paths();
require rtrim($paths->systemDirectory, '\\/ ') . DIRECTORY_SEPARATOR . 'bootstrap.php';
require_once SYSTEMPATH . 'Config/DotEnv.php';
(new CodeIgniter\Config\DotEnv(ROOTPATH))->load();
require_once APPPATH . 'ThirdParty/PHP-Hooks/php-hooks.php';
helper(['language', 'general', 'date_time']);

$app = \Config\Services::codeigniter();
$app->initialize();

$pass = 0;
$fail = 0;
$check = function ($name, $condition) use (&$pass, &$fail) {
    if ($condition) {
        $pass++;
        echo "[PASS] $name\n";
    } else {
        $fail++;
        echo "[FAIL] $name\n";
    }
};

$projects = (new ReflectionClass(App\Controllers\Projects::class))->newInstanceWithoutConstructor();
$statusValuesMethod = new ReflectionMethod(App\Controllers\Projects::class, '_get_task_status_export_values');
$statusValuesMethod->setAccessible(true);

$toDo = (object) array(
    'status_key_name' => 'to_do',
    'status_title' => 'Unused fallback',
    'status_changed_at' => '2026-12-22 06:04:00',
    'created_at' => '2026-12-21 12:00:00'
);
$toDoValues = $statusValuesMethod->invoke($projects, $toDo, '2026-12-22 06:05:00');
$check('To do status and status update time are distinct values',
    $toDoValues['status'] === app_lang('to_do')
    && $toDoValues['status_updated_time'] === app_lang('today') . ', 11:34 AM');

$inProgress = (object) array(
    'status_key_name' => 'in_progress',
    'status_title' => 'Unused fallback',
    'status_changed_at' => '2026-12-22 06:03:00',
    'created_at' => '2026-12-20 12:00:00'
);
$inProgressValues = $statusValuesMethod->invoke($projects, $inProgress, '2026-12-22 06:05:00');
$check('In progress timestamp uses status_changed_at and existing timezone formatting',
    $inProgressValues['status'] === app_lang('in_progress')
    && $inProgressValues['status_updated_time'] === app_lang('today') . ', 11:33 AM');

$noStatusChange = (object) array(
    'status_key_name' => 'to_do',
    'status_title' => 'Unused fallback',
    'status_changed_at' => null,
    'created_at' => '2026-12-21 12:00:00'
);
$noStatusChangeValues = $statusValuesMethod->invoke($projects, $noStatusChange, '2026-12-22 06:05:00');
$check('Missing status update time stays blank instead of using creation time',
    $noStatusChangeValues['status_updated_time'] === '');

$summaryMethod = new ReflectionMethod(App\Controllers\Projects::class, '_task_export_point_summary_rows');
$summaryMethod->setAccessible(true);
$summaryResult = array(
    'total_earned_score_label' => '12',
    'solo_earned_points_label' => '5',
    'solo_overall_points_label' => '8',
    'collab_earned_points_label' => '7',
    'collab_overall_points_label' => '9',
    'total_given_points_label' => '17',
    'total_gained_points_label' => '12',
    'previous_month_gained_points_title' => 'Previous month',
    'previous_month_gained_points_label' => '4',
    'this_month_gained_points_title' => 'This month',
    'this_month_gained_points_label' => '8'
);
$summaryRows = $summaryMethod->invoke($projects, array(), $summaryResult, array(), true);
$check('Export summary rows retain the shifted gained-points column',
    count($summaryRows[1]) === 18 && $summaryRows[1][16] === '12');

$view = file_get_contents(FCPATH . 'app/Views/projects/tasks/my_tasks.php');
$controller = file_get_contents(FCPATH . 'app/Controllers/Projects.php');
$check('Excel and Print select the separate status and timestamp columns',
    strpos($view, "printColumns: combineCustomFieldsColumns([1, 2, 3, 5, 7, 9, 10, 11, 13, 14, 15, 16]") !== false
    && strpos($view, "xlsColumns: combineCustomFieldsColumns([1, 2, 3, 5, 7, 9, 10, 11, 13, 14, 15, 16]") !== false
    && strpos($view, "title: 'Status Updated Time'") !== false
    && strpos($controller, '$row_data[] = $status_export_values["status"];') !== false
    && strpos($controller, '$row_data[] = $status_export_values["status_updated_time"];') !== false);

echo "\nPASS=$pass FAIL=$fail\n";
exit($fail ? 1 : 0);
