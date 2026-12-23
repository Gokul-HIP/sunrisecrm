<?php load_css(array("assets/css/tasks-ui.css")); ?>
<div id="page-content" class="page-wrapper clearfix grid-button all-tasks-view tasks-ui">

    <div class="tasks-sticky">
        <div class="tasks-card tasks-header-card">
            <ul class="nav nav-tabs title task-list-sticky-title" role="tablist">
                <li class="title-tab my-tasks"><h4 class="pl15 pt10 pr15"><?php echo app_lang("tasks"); ?></h4></li>

                <?php echo view("projects/tasks/tabs", array("active_tab" => "tasks_list", "selected_tab" => $tab)); ?>

                <?php echo view("projects/tasks/task_status_counts"); ?>

                <div class="tab-title clearfix no-border">
                    <div class="title-button-group">
                        <?php echo view("projects/tasks/monthly_points_widget", array(
                            "widget_id" => "tasks-list-monthly-points",
                            "theme" => "light",
                            "default_user_id" => $login_user->id,
                            "user_selector" => ".all-tasks-view [name='specific_user_id']"
                        )); ?>
                        <?php
                        if ($login_user->user_type == "staff") {
                            echo modal_anchor("", "<i data-feather='edit-2' class='icon-16'></i> " . app_lang('batch_update'), array("class" => "btn btn-info text-white hide batch-update-btn", "title" => app_lang('batch_update')));
                            echo js_anchor("<i data-feather='check-square' class='icon-16 ml15'></i> " . app_lang("batch_update"), array("class" => "btn btn-default hide batch-active-btn"));
                            echo js_anchor("<i data-feather='x' class='icon-16'></i> " . app_lang("cancel_selection"), array("class" => "hide btn btn-default batch-cancel-btn"));
                        }
                        if ($can_create_tasks) {
                            echo modal_anchor(get_uri("projects/import_tasks_modal_form"), "<i data-feather='upload' class='icon-16'></i> " . app_lang('import_tasks'), array("class" => "btn btn-default", "title" => app_lang('import_tasks')));
                            echo modal_anchor(get_uri("projects/task_modal_form"), "<i data-feather='plus-circle' class='icon-16'></i> " . app_lang('add_multiple_tasks'), array("class" => "btn btn-default", "title" => app_lang('add_multiple_tasks'), "data-post-add_type" => "multiple"));
                            echo modal_anchor(get_uri("projects/task_modal_form"), "<i data-feather='plus-circle' class='icon-16'></i> " . app_lang('add_task'), array("class" => "btn btn-default", "title" => app_lang('add_task')));
                        }
                        ?>
                    </div>
                </div>

            </ul>
        </div>

        <div class="tasks-card tasks-filter-card" id="tasks-filter-card">
            <?php echo view("projects/tasks/task_points_summary", array("summary_id" => "task-points-summary")); ?>
        </div>
    </div>

    <div class="tasks-card tasks-table-card">
        <div class="table-responsive">
            <table id="task-table" class="display" cellspacing="0" width="100%">            
            </table>
        </div>
    </div>
</div>

<?php
//if we get any task parameter, we'll show the task details modal automatically
$preview_task_id = get_array_value($_GET, 'task');
if ($preview_task_id) {
    echo modal_anchor(get_uri("projects/task_view"), "", array("id" => "preview_task_link", "title" => app_lang('task_info') . " #$preview_task_id", "data-post-id" => $preview_task_id));
}

$statuses = array();
$in_review_status_id = function_exists('get_in_review_task_status_id') ? (int) get_in_review_task_status_id() : 0;
$changes_status_id = function_exists('get_changes_task_status_id') ? (int) get_changes_task_status_id() : 0;
$review_workflow_enabled = get_setting("task_review_workflow_enabled");

foreach ($task_statuses as $status) {
    if (!$review_workflow_enabled && ($status->id == $changes_status_id || $status->key_name === "changes")) {
        continue; // Changes is not offered when review workflow is disabled
    }

    $is_selected = false;

    if (isset($selected_status_id) && $selected_status_id) {
        //if there is any specific status selected, select only the status.
        if ($selected_status_id == $status->id) {
            $is_selected = true;
        }
    } else if ($status->key_name != "done") {
        $is_selected = true;
    }

    $statuses[] = array("text" => ($status->key_name ? app_lang($status->key_name) : $status->title), "value" => $status->id, "isChecked" => $is_selected);
}
?>

<?php echo view("projects/tasks/created_date_apply_filter_js"); ?>
<?php echo view("projects/tasks/monthly_points_widget_js"); ?>
<?php echo view("projects/tasks/task_points_summary_js"); ?>

<script type="text/javascript">
    $(document).ready(function () {

        var showOption = true,
                optionVisibility = <?php echo !empty($show_task_options) ? 'true' : 'false'; ?>,
                optionColumnClass = "w100",
                idColumnClass = "w10p",
                titleColumnClass = "";

        if (isMobile()) {
            showOption = false;
            idColumnClass = "w25p";
            titleColumnClass = "w75p";
        }

        // One-time column visibility/layout fix after first render.
        // Do NOT bind to draw.dt — server-side tables redraw often and must not re-run this each time.
        var fixTaskTableColumnsOnce = function () {
            if (!showOption || $("#task-table").data("columns-fixed")) {
                return;
            }
            try {
                var table = $("#task-table").DataTable();
                [3, 5, 7, 9, 10, 11, 12, 15].forEach(function (colIndex) {
                    if (!table.column(colIndex).visible()) {
                        table.column(colIndex).visible(true, false);
                    }
                });
                table.columns.adjust();
                $("#task-table").data("columns-fixed", true);
            } catch (e) {
            }
        };

        if ($.fn.dataTable && $.fn.dataTable.isDataTable("#task-table")) {
            return;
        }

        if (typeof initTaskPointsSummary === "function") {
            initTaskPointsSummary("task-table", "task-points-summary");
        }

        $("#task-table").appTable({
            source: '<?php echo_uri("projects/my_tasks_list_data") ?>',
            serverSide: true,
            order: [[1, "desc"]],
            lengthMenu: [[10, 25, 50, 100, 200], [10, 25, 50, 100, "<?php echo app_lang('all'); ?>"]],
            responsive: false, //hide responsive (+) icon
            stateSave: false, // don't restore hidden columns from an old mobile/eye-off session
            filterDropdown: [
                {name: "specific_user_id", class: "w200", options: <?php echo $team_members_dropdown; ?>, searchable: true},
                {name: "created_by", class: "w200", options: <?php echo isset($created_by_dropdown) ? $created_by_dropdown : '[]'; ?>, searchable: true},
                {name: "milestone_id", class: "w150", options: [{id: "", text: "- <?php echo app_lang('milestone'); ?> -"}], dependency: ["project_id"], dataSource: '<?php echo_uri("projects/get_milestones_for_filter") ?>'}, //milestone is dependent on project
                {name: "priority_id", class: "w100", options: <?php echo $priorities_dropdown; ?>},
                {name: "project_id", class: "w200", options: <?php echo $projects_dropdown; ?>, dependent: ["milestone_id"]}, //reset milestone on changing of project
                {name: "quick_filter", class: "w200", showHtml: true, options: <?php echo view("projects/tasks/quick_filters_dropdown"); ?>}
                , <?php echo $custom_field_filters; ?>
            ],
            rangeDatepicker: [],
            singleDatepicker: [{name: "deadline", defaultText: "<?php echo app_lang('deadline') ?>",
                    options: [
                        {value: "expired", text: "<?php echo app_lang('expired') ?>", isSelected: <?php echo (!empty($selected_deadline) && $selected_deadline === "expired") ? "true" : "false"; ?>},
                        {value: moment().format("YYYY-MM-DD"), text: "<?php echo app_lang('today') ?>"},
                        {value: moment().add(1, 'days').format("YYYY-MM-DD"), text: "<?php echo app_lang('tomorrow') ?>"},
                        {value: moment().add(7, 'days').format("YYYY-MM-DD"), text: "<?php echo sprintf(app_lang('in_number_of_days'), 7); ?>"},
                        {value: moment().add(15, 'days').format("YYYY-MM-DD"), text: "<?php echo sprintf(app_lang('in_number_of_days'), 15); ?>"}
                    ]}],
            multiSelect: [
                {
                    name: "status_id",
                    text: "<?php echo app_lang('status'); ?>",
                    options: <?php echo json_encode($statuses); ?>
                }
            ],
            columns: [
                {visible: false, searchable: false},
                {title: '<?php echo app_lang("id") ?>', "class": "c-id c-chk " + idColumnClass, className: "c-id c-chk " + idColumnClass, order_by: "id"},
                {title: '<?php echo app_lang("title") ?>', "class": "c-title " + titleColumnClass, className: "c-title " + titleColumnClass, order_by: "title"},
                {title: '<?php echo app_lang("selected_month_task_points") ?>', "class": "c-score", className: "c-score", visible: showOption, order_by: "points"},
                {visible: false, searchable: false, order_by: "start_date"},
                {title: '<?php echo app_lang("start_date") ?>', "class": "c-start", className: "c-start", "iDataSort": 4, visible: showOption, order_by: "start_date"},
                {visible: false, searchable: false, order_by: "deadline"},
                {title: '<?php echo app_lang("deadline") ?>', "class": "c-deadline", className: "c-deadline", "iDataSort": 6, visible: showOption, order_by: "deadline"},
                {title: '<?php echo app_lang("milestone") ?>', "class": "c-milestone", className: "c-milestone", visible: false, searchable: false, order_by: "milestone"},
                {title: '<?php echo app_lang("project") ?>', "class": "c-project", className: "c-project", visible: showOption, order_by: "project"},
                {title: '<?php echo app_lang("assigned_to") ?>', "class": "c-assignee", className: "c-assignee", visible: showOption, order_by: "assigned_to"},
                {title: '<?php echo app_lang("collaborators") ?>', "class": "c-collab", className: "c-collab", visible: showOption},
                {title: '<?php echo app_lang("status") ?>', "class": "c-status", className: "c-status", visible: showOption, order_by: "status"},
                {title: '<?php echo app_lang("status") ?>', visible: false, searchable: false},
                {title: 'Status Updated Time', visible: false, searchable: false},
                {title: '<?php echo app_lang("created_at") ?>', "class": "c-created", className: "c-created", visible: showOption, order_by: "created_date"},
                {title: '<?php echo app_lang("gained_points") ?>', visible: false, searchable: false},
                {title: '<?php echo app_lang("gained_score") ?>', visible: false, searchable: false},
                {title: '<?php echo app_lang("actual_point") ?>', visible: false, searchable: false}
<?php echo $custom_field_headers; ?>,
                {title: '<i data-feather="menu" class="icon-16"></i>', visible: optionVisibility, "class": "c-actions text-center option " + optionColumnClass, className: "c-actions text-center option " + optionColumnClass}
            ],
            printColumns: (function () {
                var cols = combineCustomFieldsColumns([1, 2, 3, 5, 7, 9, 10, 11, 13, 14, 15, 16, 17, 18], '<?php echo $custom_field_headers; ?>');
                var idxActual = cols.indexOf(18);
                if (idxActual > -1) { cols.splice(idxActual, 1); }
                var idxGained = cols.indexOf(17);
                if (idxGained > -1) { cols.splice(idxGained, 1); }
                cols.splice(3, 0, 18, 17);
                return cols;
            })(),
            xlsColumns: (function () {
                var cols = combineCustomFieldsColumns([1, 2, 3, 5, 7, 9, 10, 11, 13, 14, 15, 16, 17, 18], '<?php echo $custom_field_headers; ?>');
                var idxActual = cols.indexOf(18);
                if (idxActual > -1) { cols.splice(idxActual, 1); }
                var idxGained = cols.indexOf(17);
                if (idxGained > -1) { cols.splice(idxGained, 1); }
                cols.splice(3, 0, 18, 17);
                return cols;
            })(),
            rowCallback: function (nRow, aData, iDisplayIndex, iDisplayIndexFull) {
                $('td:eq(0)', nRow).attr("style", "border-left:5px solid " + aData[0] + " !important;");

                //add activated sub task filter class
                setTimeout(function () {
                    var searchValue = $('#task-table').closest(".dataTables_wrapper").find("input[type=search]").val();
                    if (searchValue && typeof searchValue === "string" && searchValue.substring(0, 1) === "#") {
                        $('#task-table').find("[main-task-id='" + searchValue + "']").removeClass("filter-sub-task-button").addClass("remove-filter-button sub-task-filter-active");
                    }
                }, 50);
            },
            onRelaodCallback: function () {
                hideBatchTasksBtn(true);
            },
            onInitComplete: function () {
                if (!showOption) {
                    window.scrollTo(0, 210); //scroll to the content for mobile devices
                }

                if (optionVisibility && typeof feather !== "undefined") {
                    feather.replace();
                }

                initTasksCreatedDateApplyFilter({
                    instanceId: "task-table",
                    mode: "table",
                    $toolbar: (function () {
                        var $toolbar = $("#tasks-filter-card .custom-toolbar");
                        if ($toolbar.length) {
                            return $toolbar;
                        }
                        return $("#task-table").closest(".dataTables_wrapper").find(".custom-toolbar");
                    })()
                });

                if (typeof initMonthlyTaskPointsWidget === "function") {
                    initMonthlyTaskPointsWidget("tasks-list-monthly-points");
                }

                if (typeof initTaskPointsSummary === "function") {
                    initTaskPointsSummary("task-table", "task-points-summary");
                    try {
                        var applySummary = $("#task-points-summary").data("apply-summary");
                        var json = $("#task-table").DataTable().ajax.json();
                        if (typeof applySummary === "function") {
                            applySummary(json);
                        }
                    } catch (e) {
                    }
                }

                if (typeof pinTaskListHeader === "function") {
                    pinTaskListHeader("task-table", "task-points-summary");
                }

                if (typeof initTasksUiLayout === "function") {
                    initTasksUiLayout();
                }

                requestAnimationFrame(fixTaskTableColumnsOnce);
            }
        });


        //open task details modal automatically 

        if ($("#preview_task_link").length) {
            $("#preview_task_link").trigger("click");
        }

        setTimeout(function () {
            var tab = "<?php echo $tab; ?>";
            if (tab === "tasks_list") {
                $(".js-cookie-tab[data-tab='tasks_list'] a").trigger("click");
                setCookie("selected_tab_" + "<?php echo $login_user->id; ?>", "tasks_list");
            }
        }, 210);

    });
</script>

<?php load_js(array("assets/js/tasks-ui.js")); ?>
<?php echo view("projects/tasks/batch_update/batch_update_script"); ?>
<?php echo view("projects/tasks/update_task_script"); ?>
<?php echo view("projects/tasks/update_task_read_comments_status_script"); ?>
<?php echo view("projects/tasks/quick_filters_helper_js"); ?>