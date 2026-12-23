<?php
$review_workflow_enabled = get_setting("task_review_workflow_enabled");
$changes_status_id = function_exists('get_changes_task_status_id') ? (int) get_changes_task_status_id() : 0;
$done_status_id = function_exists('get_done_task_status_id') ? (int) get_done_task_status_id() : 0;
$status_dropdown = array();
$status_dropdown_no_done = array();
$done_status_text = app_lang("done");
foreach ($task_statuses as $status) {
    if ((int) $status->id === $changes_status_id || $status->key_name === "changes") {
        continue; // Never offer Changes in quick status menu
    }
    $label = $status->key_name ? app_lang($status->key_name) : $status->title;
    $item = array("id" => $status->id, "text" => $label);
    $status_dropdown[] = $item;
    if (($done_status_id && (int) $status->id === $done_status_id) || $status->key_name === "done") {
        $done_status_text = $label;
    } else {
        $status_dropdown_no_done[] = $item;
    }
}
?>


<script type="text/javascript">
    $(document).ready(function () {
        if (window.taskStatusUpdaterBound) {
            return;
        }
        window.taskStatusUpdaterBound = true;

        var taskStatusDropdownAll = <?php echo json_encode($status_dropdown); ?>;
        var taskStatusDropdownNoDone = <?php echo json_encode($status_dropdown_no_done); ?>;
        var taskDoneStatusId = "<?php echo $done_status_id; ?>";
        var taskDoneStatusText = <?php echo json_encode($done_status_text); ?>;
        var taskChangesStatusId = "<?php echo $changes_status_id; ?>";
        var taskChangesStatusText = <?php echo json_encode(app_lang("changes")); ?>;

        $('body').on('click', '[data-act=update-task-status]', function () {
            var currentVal = String($(this).attr('data-value') || "");
            var canMarkDone = $(this).attr('data-can-mark-done') !== "0";
            var dropdownData = canMarkDone ? taskStatusDropdownAll.slice() : taskStatusDropdownNoDone.slice();
            if (!canMarkDone && taskDoneStatusId && currentVal === String(taskDoneStatusId)) {
                dropdownData.push({id: taskDoneStatusId, text: taskDoneStatusText});
            }
            if (taskChangesStatusId && currentVal === String(taskChangesStatusId)) {
                dropdownData.push({id: taskChangesStatusId, text: taskChangesStatusText});
            }

            $(this).appModifier({
                value: currentVal,
                actionUrl: '<?php echo_uri("projects/save_task_status") ?>/' + $(this).attr('data-id'),
                select2Option: {data: dropdownData},
                onSuccess: function (response, newValue) {
                    if (response.success) {
                        if (response.timer_stopped_for_review && response.timer_stopped_message) {
                            appAlert.info(response.timer_stopped_message, {duration: 6000});
                        }
                        var rowData = ($(".all-tasks-view #task-table").length && response.all_tasks_data) ? response.all_tasks_data : response.data;
                        $("#task-table").appTable({newData: rowData, dataId: response.id});
                        if (typeof window.refreshTaskPointsWidgets === "function") {
                            window.refreshTaskPointsWidgets();
                        }
                        if ($("#task-table").length) {
                            $("#task-table").appTable({reload: true, keepPage: true});
                        }
                    } else if (response && response.message) {
                        appLoader.hide();
                        appAlert.error(response.message);
                    }
                }
            });

            return false;
        });

        $('body').on('click', '[data-act=update-task-status-checkbox]', function () {
            var $checkbox = $(this).find("span");
            var wasChecked = $checkbox.hasClass("checkbox-checked");
            $checkbox.removeClass("checkbox-checked");
            $checkbox.addClass("inline-loader");
            $.ajax({
                url: '<?php echo_uri("projects/save_task_status") ?>/' + $(this).attr('data-id'),
                type: 'POST',
                dataType: 'json',
                data: {value: $(this).attr('data-value')},
                success: function (response) {
                    if (response.success) {
                        if (response.timer_stopped_for_review && response.timer_stopped_message) {
                            appAlert.info(response.timer_stopped_message, {duration: 6000});
                        }
                        var rowData = ($(".all-tasks-view #task-table").length && response.all_tasks_data) ? response.all_tasks_data : response.data;
                        $("#task-table").appTable({newData: rowData, dataId: response.id});
                        if (typeof window.refreshTaskPointsWidgets === "function") {
                            window.refreshTaskPointsWidgets();
                        }
                        if ($("#task-table").length) {
                            $("#task-table").appTable({reload: true, keepPage: true});
                        }
                    } else {
                        $checkbox.removeClass("inline-loader");
                        if (wasChecked) {
                            $checkbox.addClass("checkbox-checked");
                        }
                        if (response && response.message) {
                            appAlert.error(response.message);
                        }
                    }
                }
            });
        });
    });
</script>