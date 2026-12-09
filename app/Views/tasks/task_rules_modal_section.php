<?php
helper('task_rules');

$selected_department = "";
$selected_sub_department = "";
$selected_rule_id = "";
$selected_suggested_points = "";

$selected_rule_title = "";
$is_multi_add = (isset($add_type) && $add_type === "multiple");
if (!$is_multi_add && isset($model_info) && is_object($model_info) && !empty($model_info->id) && task_rules_tables_exist()) {
    try {
        $Task_meta_model = model("App\Models\Task_meta_model");
        $task_meta = $Task_meta_model->get_by_task_id($model_info->id);
        if ($task_meta) {
            $selected_department = $task_meta->department;
            $selected_sub_department = $task_meta->sub_department;
            $selected_rule_id = $task_meta->rule_id;
            $selected_suggested_points = $task_meta->suggested_points;
            if (!empty($selected_rule_id)) {
                $Task_rules_model = model("App\Models\Task_rules_model");
                $rule_obj = $Task_rules_model->get_one((int) $selected_rule_id);
                if ($rule_obj && !empty($rule_obj->task)) {
                    $selected_rule_title = (string) $rule_obj->task;
                }
            }
        }
    } catch (\Throwable $e) {
        log_message('error', 'Task rules meta load error: ' . $e->getMessage());
    }
}
?>

<style>
    .task-title-rule-wrap {
        position: relative;
    }
    #task-rule-did-you-mean-row {
        position: absolute;
        top: 100%;
        left: 0;
        right: 0;
        z-index: 1060;
        background: #ffffff;
        border: 1px solid #cbd5e1;
        border-radius: 0 0 8px 8px;
        margin-top: 2px;
        box-shadow: 0 10px 25px rgba(15, 23, 42, 0.14);
        overflow: hidden;
        overscroll-behavior: contain;
        display: none;
    }
    .task-rule-dropdown-header {
        background: #f8fafc;
        border-bottom: 1px solid #e2e8f0;
        padding: 6px 12px;
        font-size: 11px;
        font-weight: 600;
        color: #475569;
    }
    #task-rule-did-you-mean-list {
        max-height: 255px;
        overflow-y: auto;
        overscroll-behavior: contain;
        -webkit-overflow-scrolling: touch;
    }
    .task-rule-subdept-heading {
        position: sticky;
        top: 0;
        z-index: 1;
        background: #f1f5f9;
        border-top: 1px solid #e2e8f0;
        border-bottom: 1px solid #e2e8f0;
        padding: 6px 12px;
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.03em;
        text-transform: uppercase;
        color: #334155;
    }
    .task-rule-subdept-heading:first-child {
        border-top: none;
    }
    .task-rule-pick-item {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 10px;
        padding: 8px 12px;
        border-bottom: 1px solid #f1f5f9;
        color: #1e293b;
        text-decoration: none;
        cursor: pointer;
        transition: background-color 0.12s ease;
    }
    .task-rule-pick-item:last-child {
        border-bottom: none;
    }
    .task-rule-pick-item:hover,
    .task-rule-pick-item.is-active {
        background: #eff6ff;
        color: #1e40af;
        text-decoration: none;
    }
    .task-rule-pick-item.is-selected {
        background: #f0fdf4;
    }
    .task-rule-pick-title {
        font-size: 13px;
        font-weight: 600;
        line-height: 1.35;
    }
    .task-rule-pick-meta {
        font-size: 11px;
        color: #64748b;
        margin-top: 2px;
    }
    .task-rule-pick-badges {
        display: flex;
        align-items: center;
        gap: 6px;
        flex-shrink: 0;
        font-size: 11px;
        color: #475569;
        white-space: nowrap;
        margin-top: 1px;
    }
    .task-rule-pts-pill {
        background: #eef2ff;
        color: #4338ca;
        padding: 2px 7px;
        border-radius: 999px;
        font-weight: 600;
    }
</style>

<div class="form-group" id="task-rule-dept-section">
    <div class="row">
        <label for="task_department" class="col-md-3"><?php echo app_lang('department'); ?></label>
        <div class="col-md-9">
            <?php
            $dept_options = array("" => "-");
            foreach (task_rules_departments() as $d) {
                $dept_options[$d] = $d;
            }
            echo form_dropdown("task_department", $dept_options, array($selected_department), "id='task_department' class='select2'");
            ?>
            <div id="task-rule-dept-hint" class="text-warning small mt-1" style="display: none; color: #d97706; font-size: 12px; margin-top: 4px;">
                <i data-feather="info" class="icon-14"></i> <?php echo app_lang('choose_department_to_get_points_and_time'); ?>
            </div>
        </div>
    </div>
</div>

<input type="hidden" name="task_sub_department" id="task_sub_department" value="<?php echo esc($selected_sub_department); ?>" />
<input type="hidden" name="task_rule_id" id="task_rule_id" value="<?php echo esc($selected_rule_id); ?>" />
<input type="hidden" name="task_suggested_points" id="task_suggested_points" value="<?php echo esc($selected_suggested_points); ?>" />

<div id="task-rule-did-you-mean-row" role="listbox" aria-label="<?php echo esc(app_lang('did_you_mean'), 'attr'); ?>">
    <div class="task-rule-dropdown-header" id="task-rule-did-you-mean-header">
        <i data-feather="help-circle" class="icon-14" style="vertical-align: -2px;"></i> <?php echo app_lang('did_you_mean'); ?>
    </div>
    <div id="task-rule-did-you-mean-list"></div>
</div>

<div class="form-group" id="task-rule-suggestion-row" style="<?php echo $selected_rule_title ? '' : 'display: none;'; ?> margin-top: -5px; margin-bottom: 12px;">
    <div class="row">
        <label class="col-md-3"></label>
        <div class="col-md-9">
            <div class="d-flex align-items-center" style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                <span class="text-muted small" id="task-rule-suggestion-text" style="color: #64748b; font-size: 12px;">
                    <?php
                    if ($selected_rule_title) {
                        echo esc("Selected: " . $selected_rule_title . ($selected_suggested_points !== "" ? (" - " . $selected_suggested_points . " pts") : ""));
                    }
                    ?>
                </span>
                <a href="javascript:void(0);" id="task-rule-change-suggestion" class="small text-primary" style="font-size: 12px; text-decoration: underline; cursor: pointer;">
                    <?php echo app_lang('task_rule_change'); ?>
                </a>
                <a href="javascript:void(0);" id="task-rule-clear-suggestion" class="small text-danger" style="font-size: 12px; text-decoration: underline; cursor: pointer;">
                    <?php echo app_lang('clear_suggestion'); ?>
                </a>
            </div>
        </div>
    </div>
</div>

<script type="text/javascript">
$(document).ready(function() {
    var pointsDirty = false;
    var endTimeDirty = false;
    var deadlineDirty = false;
    var isAutomating = false;
    var canSetDirty = false;
    var isSettingDept = false;
    var activeIndex = -1;
    var currentMatches = [];
    var activeAjax = null;

    setTimeout(function() {
        canSetDirty = true;
    }, 600);

    var ccContentType = "";
    var ccContentTitle = "";
    var ccContentText = "";
    var didYouMeanLabel = <?php echo json_encode(app_lang('did_you_mean')); ?>;
    var typeToSearchHint = <?php echo json_encode(app_lang('task_rule_type_to_search')); ?>;

    function getTitleInput() {
        var $t = $("#task-form #title").first();
        if (!$t.length) {
            $t = $("#title").first();
        }
        return $t;
    }

    function focusTitleNoScroll() {
        var $t = getTitleInput();
        if ($t.length && $t[0] && typeof $t[0].focus === "function") {
            try {
                $t[0].focus({ preventScroll: true });
            } catch (e) {
                $t.focus();
            }
        }
    }

    function positionRows() {
        var $title = getTitleInput();
        if ($title.length && !$title.closest(".task-title-rule-wrap").length) {
            $title.attr("autocomplete", "off");
            $title.wrap('<div class="task-title-rule-wrap"><div class="input-group task-title-input-group"></div></div>');
            var $inputGroup = $title.closest(".task-title-input-group");
            var $toggleBtn = $('<button type="button" id="task-title-dropdown-toggle" class="btn btn-default" title="Browse or change task" aria-haspopup="listbox" aria-expanded="false" style="border: 1px solid #ced4da; border-left: 0; background: #f8fafc; color: #475569; padding: 6px 10px;"><i data-feather="chevron-down" class="icon-14"></i></button>');
            $inputGroup.append($toggleBtn);
            $title.closest(".task-title-rule-wrap").append($("#task-rule-did-you-mean-row"));
        }

        var $pointsGroup = $('select[name="points"]').closest(".form-group");
        if ($pointsGroup.length && $("#task-rule-suggestion-row").prev()[0] !== $pointsGroup[0]) {
            $("#task-rule-suggestion-row").insertAfter($pointsGroup);
        }

        var ddRow = document.getElementById("task-rule-did-you-mean-row");
        if (ddRow && !ddRow.getAttribute("data-tr-wheel-bound")) {
            ddRow.setAttribute("data-tr-wheel-bound", "1");
            ddRow.addEventListener("wheel", function(e) {
                var listEl = document.getElementById("task-rule-did-you-mean-list");
                if (!listEl) {
                    return;
                }
                var dy = e.deltaY || 0;
                var maxScroll = listEl.scrollHeight - listEl.clientHeight;
                if (maxScroll <= 0) {
                    e.preventDefault();
                    e.stopPropagation();
                    return;
                }
                if ((dy < 0 && listEl.scrollTop <= 0) || (dy > 0 && listEl.scrollTop >= maxScroll - 1)) {
                    e.preventDefault();
                }
                e.stopPropagation();
            }, { passive: false });
        }

        if (window.feather) {
            feather.replace();
        }
    }

    positionRows();
    setTimeout(positionRows, 200);

    function openDropdown() {
        positionRows();
        $("#task-rule-did-you-mean-row").show();
        $("#task-title-dropdown-toggle").attr("aria-expanded", "true");
    }

    function closeDropdown() {
        $("#task-rule-did-you-mean-row").hide();
        $("#task-title-dropdown-toggle").attr("aria-expanded", "false");
        activeIndex = -1;
    }

    function scrollListElementIntoView($list, $el) {
        if (!$list.length || !$el.length) return;
        var listEl = $list[0];
        var itemEl = $el[0];
        var itemTop = itemEl.offsetTop;
        var itemBottom = itemTop + itemEl.offsetHeight;
        var viewTop = listEl.scrollTop;
        var viewBottom = viewTop + listEl.clientHeight;
        if (itemTop < viewTop) {
            listEl.scrollTop = Math.max(0, itemTop - 32);
        } else if (itemBottom > viewBottom) {
            listEl.scrollTop = itemBottom - listEl.clientHeight;
        }
    }

    // Delegated event listeners for form inputs - only set dirty on genuine user action
    $(document).off("select2:select.tr change.tr", 'select[name="points"]')
               .on("select2:select.tr change.tr", 'select[name="points"]', function() {
        if (canSetDirty && !isAutomating) {
            pointsDirty = true;
        }
    });

    $(document).off("input.tr keyup.tr changeTime.timepicker.tr", '#end_time')
               .on("input.tr keyup.tr changeTime.timepicker.tr", '#end_time', function() {
        if (canSetDirty && !isAutomating) {
            endTimeDirty = true;
        }
    });

    $(document).off("input.tr keyup.tr changeDate.tr", '#deadline')
               .on("input.tr keyup.tr changeDate.tr", '#deadline', function() {
        if (canSetDirty && !isAutomating) {
            deadlineDirty = true;
        }
    });

    // Clear suggestion button
    $(document).off("click.tr", "#task-rule-clear-suggestion")
               .on("click.tr", "#task-rule-clear-suggestion", function(e) {
        e.preventDefault();
        $("#task_rule_id").val("");
        $("#task_suggested_points").val("");
        $("#task_sub_department").val("");
        $("#task-rule-suggestion-row").hide();
        closeDropdown();
    });

    // Change link opens dropdown in browse/search mode
    $(document).off("click.tr", "#task-rule-change-suggestion")
               .on("click.tr", "#task-rule-change-suggestion", function(e) {
        e.preventDefault();
        e.stopPropagation();
        searchDropdown({ browse: true });
        focusTitleNoScroll();
    });

    // Toggle chevron button on title input
    $(document).off("click.tr", "#task-title-dropdown-toggle")
               .on("click.tr", "#task-title-dropdown-toggle", function(e) {
        e.preventDefault();
        e.stopPropagation();
        if ($("#task-rule-did-you-mean-row").is(":visible")) {
            closeDropdown();
        } else {
            searchDropdown({ browse: true });
            focusTitleNoScroll();
        }
    });

    // Click outside closes dropdown
    $(document).off("click.trclose")
               .on("click.trclose", function(e) {
        if (!$(e.target).closest(".task-title-rule-wrap, #task-rule-change-suggestion").length) {
            closeDropdown();
        }
    });

    // Department change handler (no separate sub-department select; dropdown shows headings)
    $(document).off("change.tr", "#task_department")
               .on("change.tr", "#task_department", function() {
        var dept = $(this).val();
        if (!isSettingDept) {
            $("#task_sub_department").val("");
        }

        if (dept) {
            $("#task-rule-dept-hint").hide();
        } else if (ccContentType || ccContentTitle) {
            $("#task-rule-dept-hint").show();
        }

        if (isSettingDept) {
            return;
        }

        var titleVal = $.trim(getTitleInput().val());
        if (titleVal.length >= 2) {
            searchDropdown({ browse: false });
        } else if (dept && titleVal.length === 0) {
            searchDropdown({ browse: true });
        } else if (!dept) {
            closeDropdown();
        }
    });

    // Keyboard navigation on title input
    $(document).off("keydown.tr", "#title")
               .on("keydown.tr", "#title", function(e) {
        var isVisible = $("#task-rule-did-you-mean-row").is(":visible");
        var $items = $("#task-rule-did-you-mean-list .task-rule-pick-item");

        if (e.key === "ArrowDown" || e.keyCode === 40) {
            if (!isVisible) {
                e.preventDefault();
                searchDropdown({ browse: true });
                return;
            }
            if ($items.length) {
                e.preventDefault();
                activeIndex = (activeIndex + 1) % $items.length;
                highlightActiveItem($items);
            }
        } else if (e.key === "ArrowUp" || e.keyCode === 38) {
            if (isVisible && $items.length) {
                e.preventDefault();
                activeIndex = (activeIndex <= 0) ? ($items.length - 1) : (activeIndex - 1);
                highlightActiveItem($items);
            }
        } else if ((e.key === "Enter" || e.keyCode === 13) && isVisible && activeIndex >= 0 && currentMatches[activeIndex]) {
            e.preventDefault();
            selectRuleFromDropdown(currentMatches[activeIndex]);
        } else if (e.key === "Escape" || e.keyCode === 27) {
            if (isVisible) {
                e.stopPropagation();
                closeDropdown();
            }
        }
    });

    function highlightActiveItem($items) {
        $items.removeClass("is-active");
        if (activeIndex >= 0 && activeIndex < $items.length) {
            var $el = $items.eq(activeIndex).addClass("is-active");
            scrollListElementIntoView($("#task-rule-did-you-mean-list"), $el);
        }
    }

    // Title input search debounce
    var debounceTimer = null;
    $(document).off("input.tr", "#title")
               .on("input.tr", "#title", function() {
        if (isAutomating) {
            return;
        }
        clearTimeout(debounceTimer);
        var val = $.trim($(this).val());
        if (val.length < 2) {
            closeDropdown();
            return;
        }
        debounceTimer = setTimeout(function() {
            searchDropdown({ browse: false });
        }, 220);
    });

    function formatPtsBadge(rule) {
        if (rule.points_min === null && rule.points_max === null) {
            return "";
        }
        if (rule.points_max !== null && rule.points_max !== rule.points_min) {
            return rule.points_min + "–" + rule.points_max + " pts";
        }
        return (rule.points_min !== null ? rule.points_min : rule.points_max) + " pts";
    }

    function applyRule(rule, options) {
        if (!rule) return;
        options = options || {};

        $("#task_rule_id").val(rule.id);
        $("#task_suggested_points").val(rule.points_min !== null ? rule.points_min : "");
        $("#task_sub_department").val(rule.sub_department || "");

        var forceApply = !!options.force;

        if (forceApply) {
            pointsDirty = false;
            endTimeDirty = false;
        }

        // Set Points (only when rule defines points; leave as-is if NULL)
        var $ptsSelect = $('select[name="points"]');
        if ($ptsSelect.length && !$ptsSelect.prop("disabled") && (!pointsDirty || forceApply) && rule.points_min !== null) {
            isAutomating = true;
            $ptsSelect.val(rule.points_min).trigger('change');
            isAutomating = false;
        }

        // Set End time & Deadline
        if ((!endTimeDirty || forceApply) && rule.timing) {
            isAutomating = true;
            $("#end_time").val(rule.timing.end_time_str);

            if (rule.timing.passes_midnight && !deadlineDirty) {
                $("#deadline").val(rule.timing.deadline_date);
            } else if (!$("#deadline").val() && !deadlineDirty) {
                $("#deadline").val(rule.timing.today_date);
            }
            isAutomating = false;
        }

        var notePrefix = options.fromDropdown ? "Selected: " : "Suggested from: ";
        var note = notePrefix + rule.task;
        var ptsBadge = formatPtsBadge(rule);
        if (ptsBadge) {
            note += " - " + ptsBadge;
        }
        if (rule.time_formatted) {
            note += ", about " + rule.time_formatted;
        }

        $("#task-rule-suggestion-text").text(note);
        $("#task-rule-suggestion-row").show();
    }

    function selectRuleFromDropdown(rule) {
        if (!rule) return;

        isAutomating = true;
        isSettingDept = true;

        // Put selected task title into Title field
        var $titleInput = getTitleInput();
        $titleInput.val(rule.task).trigger("change");

        // Sync department & hidden sub-department to match selected rule
        if (rule.department && $("#task_department").val() !== rule.department) {
            $("#task_department").val(rule.department).trigger("change.select2");
            $("#task-rule-dept-hint").hide();
        }
        $("#task_sub_department").val(rule.sub_department || "");

        isSettingDept = false;
        isAutomating = false;

        applyRule(rule, { force: true, fromDropdown: true });
        closeDropdown();
        focusTitleNoScroll();
    }

    function renderDropdown(matches, hint, isBrowse) {
        var $list = $("#task-rule-did-you-mean-list").empty();
        $list[0].scrollTop = 0;

        var selectedRuleId = parseInt($("#task_rule_id").val(), 10) || 0;
        var selectedDept = $.trim($("#task_department").val() || "");
        currentMatches = matches || [];
        activeIndex = -1;

        if ((!matches || !matches.length) && hint === "type_to_search") {
            $("#task-rule-did-you-mean-header").html('<i data-feather="search" class="icon-14" style="vertical-align: -2px;"></i> ' + escapeHtml(didYouMeanLabel));
            $list.append('<div class="p-2 text-muted small" style="padding: 10px 12px; font-size: 12px; color: #64748b;">' + escapeHtml(typeToSearchHint) + '</div>');
            openDropdown();
            return;
        }

        if (!matches || !matches.length) {
            closeDropdown();
            return;
        }

        var headerText = isBrowse ? "Choose a task (click to fill Title):" : didYouMeanLabel;
        $("#task-rule-did-you-mean-header").html('<i data-feather="help-circle" class="icon-14" style="vertical-align: -2px;"></i> ' + escapeHtml(headerText));

        var lastSectionKey = "__NONE__";
        var $selectedEl = null;

        $.each(matches, function(idx, m) {
            var subName = $.trim(m.sub_department || "");
            var sectionKey = "";
            var sectionLabel = "";

            if (selectedDept !== "") {
                // Within a selected department: ungrouped titles come first WITHOUT heading;
                // each sub-department shows a heading above its titles.
                if (subName !== "") {
                    sectionKey = "SUB:" + subName;
                    sectionLabel = subName;
                } else {
                    sectionKey = "NONE";
                    sectionLabel = "";
                }
            } else {
                // Searching across all departments: group by Department + optional Sub-department
                sectionKey = (m.department || "") + "||" + subName;
                sectionLabel = subName ? (m.department + " — " + subName) : (m.department || "");
            }

            if (sectionKey !== lastSectionKey) {
                lastSectionKey = sectionKey;
                if (sectionLabel !== "") {
                    $list.append('<div class="task-rule-subdept-heading">' + escapeHtml(sectionLabel) + '</div>');
                }
            }

            var isSelected = (selectedRuleId > 0 && parseInt(m.id, 10) === selectedRuleId);
            var groupStr = $.trim(m.group_name || "");
            var ptsStr = formatPtsBadge(m);
            var timeStr = m.time_formatted ? m.time_formatted : "";

            var $item = $('<a href="javascript:void(0);" role="option" class="task-rule-pick-item' + (isSelected ? ' is-selected' : '') + '"></a>');
            var $left = $('<div style="min-width:0; flex:1;"></div>');
            $left.append('<div class="task-rule-pick-title">' + (isSelected ? '✓ ' : '') + escapeHtml(m.task) + '</div>');
            if (groupStr) {
                $left.append('<div class="task-rule-pick-meta">' + escapeHtml(groupStr) + '</div>');
            }

            var $right = $('<div class="task-rule-pick-badges"></div>');
            if (ptsStr) {
                $right.append('<span class="task-rule-pts-pill">' + escapeHtml(ptsStr) + '</span>');
            }
            if (timeStr) {
                $right.append('<span>' + escapeHtml(timeStr) + '</span>');
            }

            $item.append($left).append($right);
            $item.on("mousedown", function(e) {
                // Prevent input blur before selection completes
                e.preventDefault();
            }).on("click", function(e) {
                e.preventDefault();
                e.stopPropagation();
                selectRuleFromDropdown(m);
            });

            $list.append($item);
            if (isSelected && !$selectedEl) {
                $selectedEl = $item;
            }
        });

        openDropdown();
        if ($selectedEl) {
            scrollListElementIntoView($list, $selectedEl);
        }
    }

    function searchDropdown(opts) {
        opts = opts || {};
        var dept = $("#task_department").val() || "";
        var subDept = $("#task_sub_department").val() || "";
        var title = $.trim(getTitleInput().val());
        var selectedRuleId = $("#task_rule_id").val() || "";

        if (!opts.browse && title.length < 2) {
            closeDropdown();
            return;
        }

        if (activeAjax && activeAjax.readyState !== 4) {
            activeAjax.abort();
        }

        var postData = {
            rise_csrf_token: $("input[name='rise_csrf_token']").val() || $("meta[name='csrf-token']").attr("content") || "",
            mode: "search",
            browse: opts.browse ? 1 : 0,
            selected_rule_id: selectedRuleId,
            department: dept,
            sub_department: subDept,
            title: title
        };

        activeAjax = $.ajax({
            url: "<?php echo get_uri('task_rules/match'); ?>",
            type: "POST",
            dataType: "json",
            data: postData,
            success: function(response) {
                if (!response || !response.success) {
                    return;
                }
                renderDropdown(response.matches || [], response.hint || "", !!response.is_browse);
            }
        });
    }

    // Content Calendar link helper matching (kept intact when CC item is linked)
    function runMatch(simulateTime) {
        var dept = $("#task_department").val() || "";
        var subDept = $("#task_sub_department").val() || "";
        var title = $.trim(getTitleInput().val());

        if (!dept) {
            if (ccContentType || ccContentTitle) {
                $("#task-rule-dept-hint").show();
            }
            return;
        } else {
            $("#task-rule-dept-hint").hide();
        }

        var postData = {
            rise_csrf_token: $("input[name='rise_csrf_token']").val() || $("meta[name='csrf-token']").attr("content") || "",
            department: dept,
            sub_department: subDept,
            title: title,
            content_type: ccContentType,
            content_text: ccContentText
        };
        if (simulateTime) {
            postData.simulate_time = simulateTime;
        }

        $.ajax({
            url: "<?php echo get_uri('task_rules/match'); ?>",
            type: "POST",
            dataType: "json",
            data: postData,
            success: function(response) {
                if (!response || !response.success) {
                    return;
                }
                if (response.decision === "apply" && response.top_match) {
                    applyRule(response.top_match, { force: false, fromDropdown: false });
                } else if (response.matches && response.matches.length > 0) {
                    renderDropdown(response.matches, "", false);
                } else if (!endTimeDirty && !$("#end_time").val() && response.default_timing) {
                    isAutomating = true;
                    $("#end_time").val(response.default_timing.end_time_str);
                    if (response.default_timing.passes_midnight && !deadlineDirty) {
                        $("#deadline").val(response.default_timing.deadline_date);
                    } else if (!$("#deadline").val() && !deadlineDirty) {
                        $("#deadline").val(response.default_timing.today_date);
                    }
                    isAutomating = false;
                }
            }
        });
    }

    function escapeHtml(text) {
        if (!text) return "";
        return $('<div>').text(text).html();
    }

    window._taskRuleRunMatch = runMatch;
    window._taskRuleSearchDropdown = searchDropdown;

    $(document).on("cc_item_selected", function(e, item) {
        if (item) {
            ccContentType = item.content_type || "";
            ccContentTitle = item.title || "";
            ccContentText = item.description || "";

            var dept = $("#task_department").val();
            if (!dept) {
                $("#task-rule-dept-hint").show();
            } else {
                $("#task-rule-dept-hint").hide();
                runMatch();
            }
        }
    });
});
</script>
