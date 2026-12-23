<?php
$changes_status_id = function_exists('get_changes_task_status_id') ? (int) get_changes_task_status_id() : 0;
$done_status_id = function_exists('get_done_task_status_id') ? (int) get_done_task_status_id() : 0;
$allow_done_option = !isset($can_mark_task_done) || !empty($can_mark_task_done);

$status_dropdown_for_update = array();
// Keep current Changes label resolvable for select2 (not offered as a new choice).
if (!empty($model_info->status_id) && $changes_status_id && (int) $model_info->status_id === $changes_status_id) {
    $status_dropdown_for_update[] = array("id" => $changes_status_id, "text" => app_lang("changes"));
}
foreach ($statuses as $status) {
    if ((int) $status->id === $changes_status_id || $status->key_name === "changes") {
        continue; // Never offer Changes as a new selectable choice
    }
    if (!$allow_done_option && (($done_status_id && (int) $status->id === $done_status_id) || $status->key_name === "done") && (int) $model_info->status_id !== (int) $status->id) {
        continue; // Normal team members can move up to In review, not Done
    }
    $status_dropdown_for_update[] = array("id" => $status->id, "text" => $status->key_name ? app_lang($status->key_name) : $status->title);
}

$points_dropdown_for_update = array();
foreach ($points_dropdown as $key => $value) {
    $points_dropdown_for_update[] = array("id" => $key, "text" => $value);
}
?>


<script type="text/javascript">
    $(document).ready(function () {
        $('body').on('click', '[data-act=update-task-info]', function (e) {
            var $instance = $(this),
                    type = $(this).attr('data-act-type'),
                    source = "",
                    select2Option = {},
                    showbuttons = false,
                    placement = "bottom",
                    editableType = "select2",
                    datepicker = {};

            if (<?php echo !empty($can_edit_tasks) ? 'false' : 'true'; ?> && type !== "status_id") {
                return false;
            }

            if (type === "status_id") {
                source = <?php echo json_encode($status_dropdown_for_update); ?>;
                select2Option = {data: source};
            } else if (type === "milestone_id") {
                source = <?php echo json_encode($milestones_dropdown); ?>;
                select2Option = {data: source};
            } else if (type === "assigned_to") {
                source = <?php echo json_encode($assign_to_dropdown); ?>;
                select2Option = {data: source};
            } else if (type === "points") {
                source = <?php echo json_encode($points_dropdown_for_update); ?>;
                select2Option = {data: source};
            } else if (type === "collaborators") {
                e.stopPropagation();
                e.preventDefault();

                showbuttons = true;
                source = <?php echo json_encode($collaborators_dropdown); ?>;
                select2Option = {data: source, multiple: true};
            } else if (type === "labels") {
                e.stopPropagation();
                e.preventDefault();

                source = <?php echo json_encode($label_suggestions); ?>;
                showbuttons = true;
                select2Option = {data: source, multiple: true};
                placement = "bottom";
            } else if (type === "start_date" || type === "deadline") {
                editableType = "date";

                if (type === "deadline") {
                    datepicker["endDate"] = "<?php echo $project_deadline; ?>";

                    //don't show dates before start date
<?php if (is_date_exists($model_info->start_date)) { ?>
                        datepicker["startDate"] = "<?php echo format_to_date($model_info->start_date); ?>";
<?php } ?>
                }
            } else if (type === "priority_id") {
                source = <?php echo json_encode($priorities_dropdown); ?>;
                select2Option = {data: source};
            }

            var actionUrl = (type === "status_id")
                    ? '<?php echo_uri("projects/save_task_status") ?>/' + $(this).attr('data-id')
                    : '<?php echo_uri("projects/update_task_info") ?>/' + $(this).attr('data-id') + '/' + $(this).attr('data-act-type');

            $(this).appModifier({
                actionType: editableType,
                value: $(this).attr('data-value'),
                actionUrl: actionUrl,
                showbuttons: showbuttons,
                datepicker: datepicker,
                select2Option: select2Option,
                placement: placement,
                onSuccess: function (response, newValue) {
                    if (response.success) {
                        if (type === "assigned_to" && response.assigned_to_avatar) {
                            $("#task-assigned-to-avatar").attr("src", response.assigned_to_avatar);

                            if (response.assigned_to_id === "0") {
                                setTimeout(function () {
                                    $instance.html("<span class='text-off'><?php echo app_lang("add") . " " . app_lang("assignee"); ?><span>");
                                }, 50);
                            }
                        }

                        if (type === "status_id" && response.status_color) {
                            $instance.closest("span").css("background-color", response.status_color);
                        }

                        if (response.timer_stopped_for_review && response.timer_stopped_message) {
                            appAlert.info(response.timer_stopped_message, {duration: 6000});
                            var stoppedTaskId = $instance.attr("data-id") || response.id;
                            $("#task-running-timers-" + stoppedTaskId).remove();
                            $("#task-timer-action-" + stoppedTaskId).html(
                                "<span id='start-timer-btn-" + stoppedTaskId + "'>" +
                                "<a href='#' class='btn btn-success disabled' disabled='true' data-bs-toggle='tooltip' title='<?php echo htmlspecialchars(app_lang('cannot_start_timer_in_review'), ENT_QUOTES, 'UTF-8'); ?>'>" +
                                "<i data-feather='clock' class='icon-16'></i> <?php echo htmlspecialchars(app_lang('start_timer'), ENT_QUOTES, 'UTF-8'); ?>" +
                                "</a></span>"
                            );
                            feather.replace();
                        }

                        if (type === "milestone_id" && response.milestone_id === "0") {
                            setTimeout(function () {
                                $instance.html("<span class='text-off'><?php echo app_lang("add") . " " . app_lang("milestone"); ?><span>");
                            }, 50);
                        }

                        if (type === "points" && response.points) {
                            setTimeout(function () {
                                $instance.html(response.points);
                            }, 50);
                        }

                        if (type === "labels" && response.labels) {
                            setTimeout(function () {
                                $instance.html(response.labels);
                            }, 50);
                        }

                        if (type === "collaborators" && response.collaborators) {
                            setTimeout(function () {
                                $instance.html(response.collaborators);
                            }, 50);
                        }

                        if ((type === "start_date" || type === "deadline") && response.date) {
                            setTimeout(function () {
                                $instance.html(response.date);

                                if (type === "deadline") {
                                    $(".task-deadline-milestone-tooltip").remove();
                                }
                            }, 50);
                        }

                        if (type === "priority_id" && response.priority_pill) {
                            setTimeout(function () {
                                $instance.prepend(response.priority_pill);
                                feather.replace();
                            }, 50);
                        }

                        var rowData = ($(".all-tasks-view #task-table").length && response.all_tasks_data) ? response.all_tasks_data : response.data;
                        $("#task-table").appTable({newData: rowData, dataId: response.id});

                        appLoader.hide();
                        
                        window.reloadKanban = true; 

                        //reload gantt
                        if (typeof window.reloadGantt === "function") {
                            window.reloadGantt(true);
                        }
                    } else if (response && response.message) {
                        appLoader.hide();
                        appAlert.error(response.message);
                    }
                }
            });

            return false;
        });
    });
</script>