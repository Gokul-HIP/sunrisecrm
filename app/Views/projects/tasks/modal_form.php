<?php echo form_open(get_uri("projects/save_task"), array("id" => "task-form", "class" => "general-form", "role" => "form")); ?>
<div id="tasks-dropzone" class="post-dropzone">
    <div class="modal-body clearfix">
        <div class="container-fluid">
            <input type="hidden" name="id" value="<?php echo $add_type == "multiple" ? "" : $model_info->id; ?>" />
            <input type="hidden" name="project_id" value="<?php echo $project_id; ?>" />
            <input type="hidden" name="add_type" value="<?php echo $add_type; ?>" />
            <input type="hidden" name="ticket_id" value="<?php echo $ticket_id; ?>" />

            <?php if ($is_clone) { ?>
                <input type="hidden" name="is_clone" value="1" />
            <?php } ?>

            <?php
            try {
                helper('content_calendar');
                if (function_exists('cc_can') && cc_can('view')) {
                    echo view("content_calendar/tasks/task_modal_section", array("model_info" => $model_info, "add_type" => $add_type, "project_id" => $project_id));
                }
            } catch (\Throwable $e) {
                log_message('error', 'Content calendar task modal error: ' . $e->getMessage());
            }

            try {
                helper('task_rules');
                if (isset($login_user) && $login_user->user_type === "staff" && function_exists('task_rules_tables_exist') && task_rules_tables_exist()) {
                    echo view("tasks/task_rules_modal_section", array("model_info" => $model_info, "add_type" => $add_type));
                }
            } catch (\Throwable $e) {
                log_message('error', 'Task rules modal error: ' . $e->getMessage());
            }
            ?>

            <div class="form-group">
                <div class="row">
                    <label for="title" class=" col-md-3"><?php echo app_lang('title'); ?></label>
                    <div class=" col-md-9 form-group">
                        <?php
                        echo form_input(array(
                            "id" => "title",
                            "name" => "title",
                            "value" => $add_type == "multiple" ? "" : $model_info->title,
                            "class" => "form-control",
                            "placeholder" => app_lang('title'),
                            "autofocus" => true,
                            "data-rule-required" => true,
                            "data-msg-required" => app_lang("field_required"),
                        ));
                        ?>
                    </div>
                </div>
            </div>
            <div class="form-group">
                <div class="row">
                    <label for="description" class=" col-md-3"><?php echo app_lang('description'); ?></label>
                    <div class=" col-md-9 form-group">
                        <?php
                        echo form_textarea(array(
                            "id" => "description",
                            "name" => "description",
                            "value" => $add_type == "multiple" ? "" : process_images_from_content($model_info->description, false),
                            "class" => "form-control",
                            "placeholder" => app_lang('description'),
                            "data-rich-text-editor" => true
                        ));
                        ?>
                    </div>
                </div>
            </div>
            <?php if (!$project_id) { ?>
                <div class="form-group">
                    <div class="row">
                        <label for="project_id" class=" col-md-3"><?php echo app_lang('project'); ?></label>
                        <div class="col-md-9">
                            <?php
                            echo form_dropdown("project_id", $projects_dropdown, array($model_info->project_id), "class='select2 validate-hidden' id='project_id' data-rule-required='true', data-msg-required='" . app_lang('field_required') . "'");
                            ?>
                        </div>
                    </div>
                </div>
            <?php } ?>
            <div class="form-group">
                <div class="row">
                    <label for="points" class="col-md-3"><?php echo app_lang('points'); ?>
                        <span class="help" data-bs-toggle="tooltip" title="<?php echo app_lang('task_point_help_text'); ?>"><i data-feather="help-circle" class="icon-16"></i></span>
                    </label>

                    <div class="col-md-9">
                        <?php
                        echo form_dropdown("points", $points_dropdown, array($model_info->points), "class='select2'");
                        ?>
                    </div>
                </div>
            </div>
            <!-- <div class="form-group">
                <div class="row">
                    <label for="milestone_id" class=" col-md-3"><?php echo app_lang('milestone'); ?></label>
                    <div class="col-md-9" id="dropdown-apploader-section">
                        <?php
                        echo form_input(array(
                            "id" => "milestone_id",
                            "name" => "milestone_id",
                            "value" => $model_info->milestone_id,
                            "class" => "form-control",
                            "placeholder" => app_lang('milestone')
                        ));
                        ?>
                    </div>
                </div>
            </div> -->

            <?php if ($show_assign_to_dropdown) { ?>
                <div class="form-group">
                    <div class="row">
                        <label for="assigned_to" class=" col-md-3"><?php echo app_lang('assign_to'); ?></label>
                        <div class="col-md-9" id="dropdown-apploader-section">
                            <?php
                            echo form_input(array(
                                "id" => "assigned_to",
                                "name" => "assigned_to",
                                "value" => $model_info->assigned_to,
                                "class" => "form-control",
                                "placeholder" => app_lang('assign_to')
                            ));
                            ?>
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <div class="row">
                        <label for="collaborators" class=" col-md-3"><?php echo app_lang('collaborators'); ?></label>
                        <div class="col-md-9" id="dropdown-apploader-section">
                            <?php
                            echo form_input(array(
                                "id" => "collaborators",
                                "name" => "collaborators",
                                "value" => $model_info->collaborators,
                                "class" => "form-control",
                                "placeholder" => app_lang('collaborators')
                            ));
                            ?>
                        </div>
                    </div>
                </div>

            <?php } ?>

            <div class="form-group">
                <div class="row">
                    <label for="status_id" class=" col-md-3"><?php echo app_lang('status'); ?></label>
                    <div class="col-md-9">
                        <?php
                        $changes_status_id = function_exists('get_changes_task_status_id') ? (int) get_changes_task_status_id() : 0;

                        $done_status_id = function_exists('get_done_task_status_id') ? (int) get_done_task_status_id() : 0;
                        $allow_done_option = !isset($can_mark_task_done) || !empty($can_mark_task_done);

                        $task_status = array();
                        // Preserve current Changes label (never offered as a new selectable choice).
                        if ($model_info->status_id && $changes_status_id && (int) $model_info->status_id === $changes_status_id) {
                            $task_status[$changes_status_id] = app_lang("changes");
                        }

                        foreach ($statuses as $status) {
                            if ((int) $status->id === $changes_status_id || $status->key_name === "changes") {
                                continue; // Never offer Changes to select
                            }
                            if (!$allow_done_option && (($done_status_id && (int) $status->id === $done_status_id) || $status->key_name === "done") && (int) $model_info->status_id !== (int) $status->id) {
                                continue;
                            }
                            $task_status[$status->id] = $status->key_name ? app_lang($status->key_name) : $status->title;
                        }

                        if ($is_clone) {
                            $first_status_id = array_key_first($task_status) ?: 1;
                            echo form_dropdown("status_id", $task_status, $first_status_id, "class='select2'");
                        } else {
                            echo form_dropdown("status_id", $task_status, array($model_info->status_id), "class='select2'");
                        }
                        ?>
                    </div>
                </div>
            </div>
            <div class="form-group">
                <div class="row">
                    <label for="priority_id" class=" col-md-3"><?php echo app_lang('priority'); ?></label>
                    <div class="col-md-9">
                        <?php
                        echo form_input(array(
                            "id" => "priority_id",
                            "name" => "priority_id",
                            "value" => $model_info->priority_id,
                            "class" => "form-control",
                            "placeholder" => app_lang('priority')
                        ));
                        ?>
                    </div>
                </div>
            </div>
            <div class="form-group">
                <div class="row">
                    <label for="project_labels" class=" col-md-3"><?php echo app_lang('labels'); ?></label>
                    <div class=" col-md-9" id="dropdown-apploader-section">
                        <?php
                        echo form_input(array(
                            "id" => "project_labels",
                            "name" => "labels",
                            "value" => $model_info->labels,
                            "class" => "form-control",
                            "placeholder" => app_lang('labels')
                        ));
                        ?>
                    </div>
                </div>
            </div>
            <div class="form-group">
                <div class="row">
                    <label for="start_date" class=" col-md-3"><?php echo app_lang('start_date'); ?></label>
                    <div class=" col-md-9 form-group">
                        <?php
                        echo form_input(array(
                            "id" => "start_date",
                            "name" => "start_date",
                            "autocomplete" => "off",
                            "value" => is_date_exists($model_info->start_date) ? $model_info->start_date : "",
                            "class" => "form-control",
                            "placeholder" => "YYYY-MM-DD",
                            "data-rule-required" => true,
                            "data-msg-required" => app_lang("field_required"),
                        ));
                        ?>
                    </div>
                </div>
            </div>
            <div class="clearfix">
                <div class="row">
                    <label for="deadline" class=" col-md-3 col-sm-3"><?php echo app_lang('deadline'); ?></label>
                    <div class=" col-md-4 col-sm-4 form-group">
                        <?php
                        echo form_input(array(
                            "id" => "deadline",
                            "name" => "deadline",
                            "autocomplete" => "off",
                            "value" => is_date_exists($model_info->deadline) ? $model_info->deadline : "",
                            "class" => "form-control",
                            "placeholder" => "YYYY-MM-DD",
                            "data-rule-required" => true,
                            "data-msg-required" => app_lang("field_required"),
                            "data-rule-greaterThanOrEqual" => "#start_date",
                            "data-msg-greaterThanOrEqual" => app_lang("deadline_must_be_equal_or_greater_than_start_date")
                        ));
                        ?>
                    </div>
                    <label for="end_time" class=" col-md-2 col-sm-2"><?php echo app_lang('end_time'); ?>
                        <span class="help" data-bs-toggle="tooltip" title="<?php echo app_lang('task_end_time_help_text'); ?>"><i data-feather="help-circle" class="icon-16"></i></span>
                    </label>
                    <div class=" col-md-3 col-sm-3 form-group">
                        <?php
                        $end_time = isset($model_info->end_time) && $model_info->end_time && $model_info->end_time !== "00:00:00" ? date("h:i A", strtotime($model_info->end_time)) : "";
                        echo form_input(array(
                            "id" => "end_time",
                            "name" => "end_time",
                            "value" => $end_time,
                            "class" => "form-control",
                            "placeholder" => "hh:mm AM/PM",
                            "data-rule-required" => true,
                            "data-msg-required" => app_lang("field_required"),
                        ));
                        ?>
                    </div>
                </div>
            </div>

            <?php if (get_setting("enable_recurring_option_for_tasks")) { ?>
                <?php if (!$is_clone && $add_type !== "multiple" && !empty($model_info->recurring_task_id)) { ?>
                    <div class="form-group">
                        <div class="row">
                            <label class="col-md-3"><?php echo app_lang('recurring'); ?></label>
                            <div class="col-md-9">
                                <div class="form-control-plaintext text-off small" style="font-size: 13px;">
                                    <i data-feather="repeat" class="icon-14 me-1"></i>
                                    <?php
                                    $src_id = (int) $model_info->recurring_task_id;
                                    $src_link = modal_anchor(get_uri("projects/task_view"), "#" . $src_id, array("title" => app_lang('task_info') . " #" . $src_id, "data-post-id" => $src_id, "data-modal-lg" => "1", "class" => "text-primary text-decoration-underline"));
                                    echo sprintf(app_lang('created_by_recurring_task'), $src_link);
                                    ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php } else { ?>

                <div class="form-group">
                    <div class="row">
                        <label for="recurring" class=" col-md-3"><?php echo app_lang('recurring'); ?>  <span class="help" data-bs-toggle="tooltip" title="<?php echo app_lang('cron_job_required'); ?>"><i data-feather="help-circle" class="icon-16"></i></span></label>
                        <div class=" col-md-9 form-group">
                            <?php
                            echo form_checkbox("recurring", "1", $model_info->recurring ? true : false, "id='recurring' class='form-check-input'");
                            ?>
                        </div>
                    </div>
                </div>   

                <div id="recurring_fields" class="<?php if (!$model_info->recurring) echo "hide"; ?>"> 
                    <div class="form-group">
                        <div class="row">
                            <label for="repeat_every" class=" col-md-3"><?php echo app_lang('repeat_every'); ?></label>
                            <div class="col-md-4">
                                <?php
                                echo form_input(array(
                                    "id" => "repeat_every",
                                    "name" => "repeat_every",
                                    "type" => "number",
                                    "value" => $model_info->repeat_every ? $model_info->repeat_every : 1,
                                    "min" => 1,
                                    "class" => "form-control recurring_element",
                                    "placeholder" => app_lang('repeat_every'),
                                    "data-rule-required" => true,
                                    "data-msg-required" => app_lang("field_required")
                                ));
                                ?>
                            </div>
                            <div class="col-md-5">
                                <?php
                                echo form_dropdown(
                                        "repeat_type", array(
                                    "days" => app_lang("interval_days"),
                                    "weeks" => app_lang("interval_weeks"),
                                    "months" => app_lang("interval_months"),
                                    "years" => app_lang("interval_years"),
                                        ), $model_info->repeat_type ? $model_info->repeat_type : "months", "class='select2 recurring_element' id='repeat_type'"
                                );
                                ?>
                            </div>
                        </div>    
                    </div>    

                    <div class="form-group mb10">
                        <div class="row">
                            <label for="no_of_cycles" class=" col-md-3"><?php echo app_lang('cycles'); ?></label>
                            <div class="col-md-4">
                                <?php
                                echo form_input(array(
                                    "id" => "no_of_cycles",
                                    "name" => "no_of_cycles",
                                    "type" => "number",
                                    "min" => 1,
                                    "value" => $model_info->no_of_cycles ? $model_info->no_of_cycles : "",
                                    "class" => "form-control recurring_element",
                                    "placeholder" => app_lang('cycles')
                                ));
                                ?>
                            </div>
                            <div class="col-md-5 mt5">
                                <span class="help" data-bs-toggle="tooltip" title="<?php echo app_lang('recurring_cycle_instructions'); ?>"><i data-feather="help-circle" class="icon-16"></i></span>
                            </div>
                        </div>
                        <div class="row">
                            <div class="offset-md-3 col-md-9">
                                <small class="text-off d-block mt5" id="cycles_helper_text" style="color: #6c757d; font-size: 12px;">
                                    <?php echo app_lang('cycles_helper_text'); ?>
                                </small>
                            </div>
                        </div>
                    </div>  

                    <div class="form-group" id="recurring_preview_container">
                        <div class="row">
                            <label class="col-md-3"><?php echo app_lang('recurring_preview'); ?></label>
                            <div class="col-md-9">
                                <div id="recurring_live_preview" class="p10 rounded" style="background-color: #f0f7ff; border: 1px solid #cce5ff; color: #004085; font-size: 13px; font-weight: 500;">
                                    <i data-feather="repeat" class="icon-16 me-1 text-primary" style="vertical-align: text-bottom;"></i>
                                    <span id="recurring_preview_text"></span>
                                </div>
                            </div>
                        </div>
                    </div>  

                    <div class = "form-group hide" id = "next_recurring_date_container" >
                        <div class="row">
                            <label for = "next_recurring_date" class = " col-md-3"><?php echo app_lang('next_recurring_date'); ?>  </label>
                            <div class=" col-md-9 form-group">
                                <?php
                                echo form_input(array(
                                    "id" => "next_recurring_date",
                                    "name" => "next_recurring_date",
                                    "class" => "form-control",
                                    "placeholder" => app_lang('next_recurring_date'),
                                    "autocomplete" => "off",
                                    "data-rule-required" => true,
                                    "data-msg-required" => app_lang("field_required"),
                                ));
                                ?>
                            </div>
                        </div>
                    </div>
                </div>  

                <?php } ?>
            <?php } ?>

            <?php echo view("custom_fields/form/prepare_context_fields", array("custom_fields" => $custom_fields, "label_column" => "col-md-3", "field_column" => " col-md-9")); ?> 

            <?php echo view("includes/dropzone_preview"); ?>

            <?php if ($is_clone) { ?>
                <?php if ($has_checklist) { ?>
                    <div class="form-group">
                        <label for="copy_checklist" class=" col-md-12">
                            <?php
                            echo form_checkbox("copy_checklist", "1", true, "id='copy_checklist' class='float-start mr15 form-check-input'");
                            ?>    
                            <?php echo app_lang('copy_checklist'); ?>
                        </label>
                    </div>
                <?php } ?>

                <?php if ($has_sub_task) { ?>
                    <div class="form-group">
                        <label for="copy_sub_tasks" class=" col-md-12">
                            <?php
                            echo form_checkbox("copy_sub_tasks", "1", false, "id='copy_sub_tasks' class='float-start mr15 form-check-input'");
                            ?>    
                            <?php echo app_lang('copy_sub_tasks'); ?>
                        </label>
                    </div>
                <?php } ?>
            <?php } ?>
        </div>
    </div>

    <div class="modal-footer">
        <div id="link-of-new-view" class="hide">
            <?php
            echo modal_anchor(get_uri("projects/task_view"), "", array("data-modal-lg" => "1"));
            ?>
        </div>

        <?php if (!$model_info->id || $add_type == "multiple") { ?>
            <button class="btn btn-default upload-file-button float-start me-auto btn-sm round" type="button" style="color:#7988a2"><i data-feather="camera" class="icon-16"></i> <?php echo app_lang("upload_file"); ?></button>
        <?php } ?>

        <button type="button" class="btn btn-default" data-bs-dismiss="modal"><span data-feather="x" class="icon-16"></span> <?php echo app_lang('close'); ?></button>

        <?php if ($add_type == "multiple") { ?>
            <button id="save-and-add-button" type="button" class="btn btn-primary"><span data-feather="check-circle" class="icon-16"></span> <?php echo app_lang('save_and_add_more'); ?></button>
        <?php } else { ?>
            <?php if ($view_type !== "details") { ?>
                <button id="save-and-show-button" type="button" class="btn btn-info text-white"><span data-feather="check-circle" class="icon-16"></span> <?php echo app_lang('save_and_show'); ?></button>
            <?php } ?>
            <button type="submit" class="btn btn-primary"><span data-feather="check-circle" class="icon-16"></span> <?php echo app_lang('save'); ?></button>
        <?php } ?>
    </div>
</div>
<?php echo form_close(); ?>

<script type="text/javascript">
    $(document).ready(function () {

<?php if (!$model_info->id || $add_type == "multiple") { ?>
            var uploadUrl = "<?php echo get_uri('projects/upload_file?context=task_comment'); ?>";
            var validationUri = "<?php echo get_uri('projects/validate_project_file?context=task_comment'); ?>";

            var dropzone = attachDropzoneWithForm("#tasks-dropzone", uploadUrl, validationUri, {
                chunking: true,
                maxFileSizeByExtension: {mp4: 20 * 1024 * 1024},
                defaultMaxFileSize: 10 * 1024 * 1024
            });
<?php } ?>
        //send data to show the task after save
        window.showAddNewModal = false;

        $("#save-and-show-button, #save-and-add-button").click(function () {
            window.showAddNewModal = true;
            $("#task-form").trigger("submit");
        });

        var taskShowText = "<?php echo app_lang('task_info') ?>",
                multipleTaskAddText = "<?php echo app_lang('add_multiple_tasks') ?>",
                addType = "<?php echo $add_type; ?>";

        window.taskForm = $("#task-form").appForm({
            closeModalOnSuccess: false,
            onSubmit: function () {
                var startDate = $("#start_date").val();
                var deadline = $("#deadline").val();
                var endTime = $("#end_time").val();

                if (!startDate) {
                    $("#start_date").focus();
                    return false;
                }
                if (!deadline) {
                    $("#deadline").focus();
                    return false;
                }
                if (!endTime || endTime === "00:00" || endTime === "00:00:00" || endTime.toUpperCase() === "12:00 AM") {
                    $("#end_time").val("").focus();
                    return false;
                }
            },
            onSuccess: function (result) {
                if (result.timer_stopped_for_review && result.timer_stopped_message) {
                    appAlert.info(result.timer_stopped_message, {duration: 6000});
                }
                var rowData = ($(".all-tasks-view #task-table").length && result.all_tasks_data) ? result.all_tasks_data : result.data;
                $("#task-table").appTable({newData: rowData, dataId: result.id});
                $("#reload-kanban-button:visible").trigger("click");

                $("#save_and_show_value").append(result.save_and_show_link);

                if (window.showAddNewModal) {
                    var $taskViewLink = $("#link-of-new-view").find("a");

                    if (addType === "multiple") {
                        //add multiple tasks
                        $taskViewLink.attr("data-action-url", "<?php echo get_uri("projects/task_modal_form"); ?>");
                        $taskViewLink.attr("data-title", multipleTaskAddText);
                        $taskViewLink.attr("data-post-last_id", result.id);
                        $taskViewLink.attr("data-post-project_id", "<?php echo $project_id; ?>");
                        $taskViewLink.attr("data-post-add_type", "multiple");
                    } else {
                        //save and show
                        $taskViewLink.attr("data-action-url", "<?php echo get_uri("projects/task_view"); ?>");
                        $taskViewLink.attr("data-title", taskShowText + " #" + result.id);
                        $taskViewLink.attr("data-post-id", result.id);
                    }

                    $taskViewLink.trigger("click");
                } else {
                    window.taskForm.closeModal();

                    if (window.refreshAfterAddTask) {
                        window.refreshAfterAddTask = false;
                        location.reload();
                    }
                }
                
                window.reloadKanban = true; 

                if (typeof window.reloadGantt === "function") {
                    window.reloadGantt(true);
                }
            },
            onAjaxSuccess: function (result) {
                if (!result.success && result.next_recurring_date_error) {
                    $("#next_recurring_date").val(result.next_recurring_date_value);
                    $("#next_recurring_date_container").removeClass("hide");

                    $("#task-form").data("validator").showErrors({
                        "next_recurring_date": result.next_recurring_date_error
                    });
                }

                if (!result.success && result.points_second_edit_error) {
                    $("#task-form").data("validator").showErrors({
                        "points": result.message
                    });
                }

                if (!result.success && result.date_required_error) {
                    $("#task-form").data("validator").showErrors({
                        "deadline": result.message
                    });
                }
            }
        });
        $("#task-form .select2").select2();
        setTimeout(function () {
            $("#title").focus();
        }, 200);

        setDatePicker("#start_date");

        setDatePicker("#deadline", {
            endDate: "<?php echo $project_deadline; ?>"
        });

        setTimePicker("#end_time", {defaultTime: false, showMeridian: true});

        $('[data-bs-toggle="tooltip"]').tooltip();

        //show/hide recurring fields
        $("#recurring").click(function () {
            if ($(this).is(":checked")) {
                $("#recurring_fields").removeClass("hide");
            } else {
                $("#recurring_fields").addClass("hide");
            }
            updateRecurringPreview();
        });

        // Live preview for recurring tasks schedule
        var recurringLang = {
            will_create_one: "<?php echo app_lang('recurring_preview_will_create_one'); ?>",
            will_create_n: "<?php echo app_lang('recurring_preview_will_create_n'); ?>",
            and_n_more: "<?php echo app_lang('recurring_preview_and_n_more'); ?>",
            repeats_until_off: "<?php echo app_lang('recurring_preview_repeats_until_off'); ?>",
            select_date: "<?php echo app_lang('recurring_preview_select_date'); ?>"
        };

        function addPeriodJs(y, m, d, n, type, tgtDay) {
            if (type === "days") {
                var dt = new Date(y, m, d + n);
                return { y: dt.getFullYear(), m: dt.getMonth(), d: dt.getDate() };
            } else if (type === "weeks") {
                var dt = new Date(y, m, d + (n * 7));
                return { y: dt.getFullYear(), m: dt.getMonth(), d: dt.getDate() };
            } else if (type === "months") {
                var origD = tgtDay ? tgtDay : d;
                var totalM = (y * 12 + m) + n;
                var tgtY = Math.floor(totalM / 12);
                var tgtM = ((totalM % 12) + 12) % 12;
                var daysInM = new Date(tgtY, tgtM + 1, 0).getDate();
                var finalD = Math.min(origD, daysInM);
                return { y: tgtY, m: tgtM, d: finalD };
            } else if (type === "years") {
                var origD = tgtDay ? tgtDay : d;
                var tgtY = y + n;
                var daysInM = new Date(tgtY, m + 1, 0).getDate();
                var finalD = Math.min(origD, daysInM);
                return { y: tgtY, m: m, d: finalD };
            }
            return { y: y, m: m, d: d };
        }

        function updateRecurringPreview() {
            if (!$("#recurring").is(":checked")) {
                return;
            }

            var cyclesVal = ($("#no_of_cycles").val() || "").toString().trim();
            var cycles = parseInt(cyclesVal, 10);
            var isIndefinite = !cyclesVal || isNaN(cycles) || cycles <= 0;

            if (isIndefinite) {
                $("#recurring_preview_text").text(recurringLang.repeats_until_off);
                if (window.feather) feather.replace();
                return;
            }

            var rawDate = $("#start_date").val() ? $("#start_date").val().trim() : "";
            if (!rawDate && $("#deadline").val()) {
                rawDate = $("#deadline").val().trim();
            }

            if (!rawDate) {
                $("#recurring_preview_text").text(recurringLang.select_date);
                if (window.feather) feather.replace();
                return;
            }

            var jsFormat = (typeof getJsDateFormat === "function") ? getJsDateFormat().toUpperCase() : "YYYY-MM-DD";
            var anchorMoment = moment(rawDate, [jsFormat, "YYYY-MM-DD", "DD-MM-YYYY", "YYYY/MM/DD"]);
            if (!anchorMoment.isValid()) {
                $("#recurring_preview_text").text(recurringLang.select_date);
                if (window.feather) feather.replace();
                return;
            }

            var anchorY = anchorMoment.year();
            var anchorM = anchorMoment.month();
            var anchorD = anchorMoment.date();
            var targetDay = anchorD;

            var repeatEvery = parseInt($("#repeat_every").val(), 10);
            if (isNaN(repeatEvery) || repeatEvery < 1) repeatEvery = 1;
            var repeatType = $("#repeat_type").val() || "months";

            var formattedDates = [];
            var maxDatesToShow = Math.min(cycles, 5);

            for (var i = 1; i <= maxDatesToShow; i++) {
                var step = addPeriodJs(anchorY, anchorM, anchorD, repeatEvery * i, repeatType, targetDay);
                var stepMoment = moment([step.y, step.m, step.d]);
                if (repeatType === "years" || step.y !== anchorY) {
                    formattedDates.push(stepMoment.format("D MMM YYYY"));
                } else {
                    formattedDates.push(stepMoment.format("D MMM"));
                }
            }

            var datesStr = formattedDates.join(", ");
            if (cycles > 5) {
                var remaining = cycles - 5;
                var moreStr = recurringLang.and_n_more.replace("%s", remaining);
                datesStr += ", " + moreStr;
            }

            var previewText = "";
            if (cycles === 1) {
                previewText = recurringLang.will_create_one.replace("%s", datesStr);
            } else {
                previewText = recurringLang.will_create_n.replace("%s", cycles).replace("%s", datesStr);
            }

            $("#recurring_preview_text").text(previewText);
            if (window.feather) feather.replace();
        }

        $("#recurring, #repeat_every, #repeat_type, #no_of_cycles, #start_date, #deadline").on("change input keyup changeDate", function () {
            updateRecurringPreview();
        });

        // Trigger on load
        setTimeout(function () {
            updateRecurringPreview();
        }, 100);

        setDatePicker("#next_recurring_date", {
            startDate: moment().add(1, 'days').format("YYYY-MM-DD") //set min date = tomorrow
        });

        $('#priority_id').select2({data: <?php echo json_encode($priorities_dropdown); ?>});
    });
</script>    

<?php echo view("projects/tasks/get_related_data_of_project_script"); ?>