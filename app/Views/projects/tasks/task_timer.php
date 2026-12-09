<?php
$in_review_id = function_exists('get_in_review_task_status_id') ? (int) get_in_review_task_status_id() : 0;
$is_task_in_review = (get_setting("task_review_workflow_enabled") && $in_review_id && isset($model_info->status_id) && (int) $model_info->status_id === $in_review_id);

if ($is_task_in_review) {
    $start_timer = js_anchor("<i data-feather='clock' class='icon-16'></i> " . app_lang('start_timer'), array('title' => app_lang('cannot_start_timer_in_review'), "data-bs-toggle" => "tooltip", "class" => "btn btn-success disabled", "disabled" => "true"));
} else if ($disable_timer) {
    $start_timer = js_anchor("<i data-feather='clock' class='icon-16'></i> " . app_lang('start_timer'), array('title' => app_lang('start_timer'), "class" => "btn btn-success disabled", "disabled" => "true", "data-action-url" => get_uri("projects/timer/" . $project_id . "/start"), "data-reload-on-success" => "1", "data-post-task_id" => $model_info->id));
} else {
    $start_timer = ajax_anchor(get_uri("projects/timer/" . $project_id . "/start"), "<i data-feather='clock' class='icon-16'></i> " . app_lang('start_timer'), array("class" => "btn btn-success", "title" => app_lang('start_timer'), "data-post-task_id" => $model_info->id, "data-real-target" => "#start-timer-btn-$model_info->id", "data-post-task_timer" => true));
}

$stop_timer = modal_anchor(get_uri("projects/stop_timer_modal_form/" . $project_id), "<i data-feather='clock' class='icon-16'></i> " . app_lang('stop_timer'), array("class" => "btn btn-danger", "id" => "task-stop-timer-btn-$model_info->id", "title" => app_lang('stop_timer'), "data-post-task_id" => $model_info->id));

if ($timer_status === "open") {
    echo "<span id='task-timer-action-$model_info->id'>" . $stop_timer . "</span>";
} else {
    echo "<span id='task-timer-action-$model_info->id'><span id='start-timer-btn-$model_info->id'>" . $start_timer . "</span></span>";
}
?>