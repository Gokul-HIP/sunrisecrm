<div class="table-responsive">
    <table id="pending-approval-table" class="display" cellspacing="0" width="100%">            
    </table>
</div>

<div id="leave-bulk-actions" class="leave-bulk-actions d-none">
    <span id="leave-bulk-selection-count" class="badge bg-warning text-dark"></span>
    <button id="approve-selected-leaves" type="button" class="btn btn-success btn-sm"><i data-feather="check-circle" class="icon-16"></i> <?php echo app_lang('approve_selected'); ?></button>
    <button id="reject-selected-leaves" type="button" class="btn btn-danger btn-sm"><i data-feather="x-circle" class="icon-16"></i> <?php echo app_lang('reject_selected'); ?></button>
</div>

<style>
    #pending-approval-table_wrapper .datatable-export {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
    }

    #pending-approval-table_wrapper .leave-bulk-actions {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
        margin-right: 4px;
    }

    #pending-approval-table th:first-child,
    #pending-approval-table td:first-child {
        text-align: center;
        vertical-align: middle;
        width: 42px;
    }

    #pending-approval-table .leave-application-select,
    #pending-approval-table #leave-select-all {
        width: 16px;
        height: 16px;
        margin: 0;
        vertical-align: middle;
    }

    @media (max-width: 767px) {
        #pending-approval-table_wrapper .leave-bulk-actions {
            width: 100%;
            margin: 0 0 6px;
        }
    }
</style>

<script type="text/javascript">
    $(document).ready(function () {
        var $table = $("#pending-approval-table");
        var selectedLeaveIds = Object.create(null);
        var isBulkUpdateInProgress = false;

        $table.appTable({
            source: '<?php echo_uri("leaves/pending_approval_list_data") ?>',
            order: [[1, "asc"]],
            columns: [
                {title: '<input id="leave-select-all" type="checkbox" class="form-check-input" aria-label="<?php echo esc(app_lang("select_all_leave_applications")); ?>">', "class": "w40 text-center all"},
                {title: '<?php echo app_lang("applicant") ?>', "class": "w20p"},
                {title: '<?php echo app_lang("leave_type") ?>'},
                {title: '<?php echo app_lang("date") ?>', "class": "w20p"},
                {title: '<?php echo app_lang("duration") ?>', "class": "w20p"},
                {title: '<?php echo app_lang("status") ?>', "class": "w15p"},
                {title: '<i data-feather="menu" class="icon-16"></i>', "class": "text-center option w100"}
            ],
            printColumns: [1, 2, 3, 4, 5],
            xlsColumns: [1, 2, 3, 4, 5]
        });

        var $bulkActions = $("#leave-bulk-actions");
        var $exportToolbar = $("#pending-approval-table_wrapper .datatable-export");
        if ($exportToolbar.length) {
            $bulkActions.prependTo($exportToolbar);
        } else {
            $bulkActions.insertBefore($table);
        }

        $table.get(0).addEventListener("click", function (event) {
            if (event.target && event.target.id === "leave-select-all") {
                event.stopPropagation();
            }
        }, true);

        function getSelectedIds() {
            return Object.keys(selectedLeaveIds);
        }

        function updateSelectionUi() {
            var selectedCount = getSelectedIds().length;
            if (selectedCount) {
                $("#leave-bulk-selection-count").text("<?php echo app_lang('selected_leave_applications_count'); ?>".replace("{count}", selectedCount));
                $bulkActions.removeClass("d-none");
            } else {
                $("#leave-bulk-selection-count").empty();
                $bulkActions.addClass("d-none");
            }

            var table = $table.DataTable();
            var $pageCheckboxes = $(table.rows({page: "current"}).nodes()).find(".leave-application-select");
            var checkedCount = $pageCheckboxes.filter(":checked").length;
            $("#leave-select-all")
                .prop("checked", $pageCheckboxes.length > 0 && checkedCount === $pageCheckboxes.length)
                .prop("indeterminate", checkedCount > 0 && checkedCount < $pageCheckboxes.length);
        }

        function syncVisibleSelections() {
            var table = $table.DataTable();
            $(table.rows({page: "current"}).nodes()).find(".leave-application-select").each(function () {
                this.checked = !!selectedLeaveIds[this.value];
            });
            updateSelectionUi();
        }

        function clearSelections() {
            selectedLeaveIds = Object.create(null);
            $(".leave-application-select").prop("checked", false);
            updateSelectionUi();
        }

        function setBulkUpdateInProgress(isInProgress) {
            isBulkUpdateInProgress = isInProgress;
            $("#approve-selected-leaves, #reject-selected-leaves").prop("disabled", isInProgress);
        }

        function submitBulkStatus(status) {
            if (isBulkUpdateInProgress) {
                return;
            }

            var selectedIds = getSelectedIds();
            if (!selectedIds.length) {
                return;
            }

            var confirmationTitle = status === "approved"
                ? <?php echo json_encode(app_lang('confirm_bulk_leave_approval')); ?>
                : <?php echo json_encode(app_lang('confirm_bulk_leave_rejection')); ?>;
            confirmationTitle = confirmationTitle.replace("{count}", selectedIds.length);

            $(status === "approved" ? "#approve-selected-leaves" : "#reject-selected-leaves").appConfirmation({
                title: confirmationTitle,
                btnConfirmLabel: <?php echo json_encode(app_lang('yes')); ?>,
                btnCancelLabel: <?php echo json_encode(app_lang('no')); ?>,
                onConfirm: function () {
                    setBulkUpdateInProgress(true);
                    appLoader.show();
                    $.ajax({
                        url: "<?php echo_uri('leaves/bulk_update_status'); ?>",
                        type: "POST",
                        dataType: "json",
                        data: {ids: selectedIds, status: status},
                        success: function (response) {
                            clearSelections();
                            $table.appTable({reload: true});

                            if (response.success) {
                                appAlert.success(response.message, {duration: 10000});
                            } else {
                                var failureDetails = (response.failed_records || []).map(function (record) {
                                    return "#" + record.id + ": " + record.reason;
                                }).join("; ");
                                appAlert.error(response.message + (failureDetails ? " " + failureDetails : ""));
                            }

                            appLoader.hide();
                            setBulkUpdateInProgress(false);
                        },
                        error: function (xhr, textStatus) {
                            appLoader.hide();
                            setBulkUpdateInProgress(false);
                            var errorMessage = (xhr.responseJSON && xhr.responseJSON.message) || <?php echo json_encode(app_lang('error_occurred')); ?>;
                            if (xhr.status) {
                                errorMessage += " (HTTP " + xhr.status + ")";
                            } else if (textStatus) {
                                errorMessage += " (" + textStatus + ")";
                            }
                            appAlert.error(errorMessage);
                        }
                    });
                }
            });
        }

        $table.on("draw.dt.leaveBulk", syncVisibleSelections);
        $table.on("search.dt.leaveBulk", clearSelections);
        $(document)
            .off("click.leaveBulk", ".leave-application-select, #leave-select-all")
            .on("click.leaveBulk", ".leave-application-select, #leave-select-all", function (event) {
                event.stopPropagation();
            })
            .off("change.leaveBulk", ".leave-application-select")
            .on("change.leaveBulk", ".leave-application-select", function () {
                if (this.checked) {
                    selectedLeaveIds[this.value] = true;
                } else {
                    delete selectedLeaveIds[this.value];
                }
                updateSelectionUi();
            })
            .off("change.leaveBulk", "#leave-select-all")
            .on("change.leaveBulk", "#leave-select-all", function (event) {
                var table = $table.DataTable();
                var shouldSelect = event.target.checked;
                $(table.rows({page: "current"}).nodes()).find(".leave-application-select").each(function () {
                    this.checked = shouldSelect;
                    if (shouldSelect) {
                        selectedLeaveIds[this.value] = true;
                    } else {
                        delete selectedLeaveIds[this.value];
                    }
                });
                updateSelectionUi();
            })
            .off("input.leaveBulk", "#pending-approval-table_wrapper .dataTables_filter input")
            .on("input.leaveBulk", "#pending-approval-table_wrapper .dataTables_filter input", clearSelections)
            .off("shown.bs.tab.leaveBulk", "#leaves-tabs a")
            .on("shown.bs.tab.leaveBulk", "#leaves-tabs a", function () {
                if ($(this).attr("data-bs-target") !== "#leave-pending-approval") {
                    clearSelections();
                }
            });

        $("#approve-selected-leaves").on("click", function (event) {
            event.stopPropagation();
            submitBulkStatus("approved");
        });
        $("#reject-selected-leaves").on("click", function (event) {
            event.stopPropagation();
            submitBulkStatus("rejected");
        });

        syncVisibleSelections();
    });
</script>

