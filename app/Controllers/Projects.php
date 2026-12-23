<?php

namespace App\Controllers;

class Projects extends Security_Controller {

    protected $Project_settings_model;
    protected $Checklist_items_model;
    protected $Likes_model;
    protected $Pin_comments_model;
    protected $File_category_model;
    protected $Task_priority_model;
    /** @var array<int, array> Phase 18 open timers keyed by task_id for the current list response */
    protected $open_timers_by_task = array();
    /** @var array<int, object> Phase 20 task rows for timesheet Details (batched) */
    protected $timesheet_tasks_by_id = array();
    /** @var array<int, string> Earliest task created_at timestamps from activity_logs keyed by task_id */
    protected $task_created_times_by_id = array();

    public function __construct() {
        parent::__construct();
        if ($this->has_all_projects_restricted_role()) {
            app_redirect("forbidden");
        }

        $this->Project_settings_model = model('App\Models\Project_settings_model');
        $this->Checklist_items_model = model('App\Models\Checklist_items_model');
        $this->Likes_model = model('App\Models\Likes_model');
        $this->Pin_comments_model = model('App\Models\Pin_comments_model');
        $this->File_category_model = model('App\Models\File_category_model');
        $this->Task_priority_model = model("App\Models\Task_priority_model");
    }

    private function can_delete_projects($project_id = 0) {
        if ($this->login_user->user_type == "staff") {
            if ($this->can_manage_all_projects()) {
                return true;
            }

            $can_delete_projects = get_array_value($this->login_user->permissions, "can_delete_projects");
            $can_delete_only_own_created_projects = get_array_value($this->login_user->permissions, "can_delete_only_own_created_projects");

            if ($can_delete_projects) {
                return true;
            }

            if ($project_id) {
                $project_info = $this->Projects_model->get_one($project_id);
                if ($can_delete_only_own_created_projects && $project_info->created_by === $this->login_user->id) {
                    return true;
                }
            } else if ($can_delete_only_own_created_projects) { //no project given and the user has partial access
                return true;
            }
        }
    }

    private function can_add_remove_project_members() {
        if ($this->login_user->user_type == "staff") {
            if ($this->login_user->is_admin) {
                return true;
            } else {
                if (get_array_value($this->login_user->permissions, "show_assigned_tasks_only") !== "1") {
                    if ($this->can_manage_all_projects()) {
                        return true;
                    } else if (get_array_value($this->login_user->permissions, "can_add_remove_project_members") == "1") {
                        return true;
                    }
                }
            }
        }
    }

    private function can_view_tasks($project_id = "", $task_id = "") {
        if ($this->login_user->user_type == "staff") {
            if ($this->can_manage_all_projects()) {
                return true;
            } else {
                if ($task_id && get_array_value($this->login_user->permissions, "show_assigned_tasks_only") == "1") {
                    //user has permission to view only assigned tasks
                    $task_info = $this->Tasks_model->get_one($task_id);
                    $collaborators_array = explode(',', $task_info->collaborators);
                    if ($task_info->assigned_to == $this->login_user->id || in_array($this->login_user->id, $collaborators_array)) {
                        return true;
                    }
                } else if ($this->is_user_a_project_member) {
                    //all team members who has access to project can view tasks
                    return true;
                }
            }
        } else {
            //check settings for client's project permission
            if (get_setting("client_can_view_tasks")) {
                //even the settings allow to create/edit task, the client can only create their own project's tasks
                return $this->is_clients_project;
            }
        }
    }

    private function can_delete_tasks() {
        if ($this->login_user->user_type == "staff") {
            if ($this->can_manage_all_projects()) {
                return true;
            } else if (get_array_value($this->login_user->permissions, "can_delete_tasks") == "1") {
                //check is user a project member
                return $this->is_user_a_project_member;
            }
        } else {
            //check settings for client's project permission
            if (get_setting("client_can_delete_tasks")) {
                return $this->is_clients_project;
            }
        }
    }

    private function can_delete_this_task($task_info) {
        if (!$task_info || !isset($task_info->id) || !$task_info->id) {
            return false;
        }

        $created_by = isset($task_info->created_by) ? (int) $task_info->created_by : 0;
        return $created_by > 0 && $created_by === (int) $this->login_user->id;
    }

    private function set_task_created_by(&$data) {
        $data["created_by"] = $this->login_user->id;
    }

    private function can_comment_on_tasks() {
        if ($this->login_user->user_type == "staff") {
            if ($this->can_manage_all_projects()) {
                return true;
            } else if (get_array_value($this->login_user->permissions, "can_comment_on_tasks") == "1") {
                //check is user a project member
                return $this->is_user_a_project_member;
            }
        } else {
            //check settings for client's project permission
            if (get_setting("client_can_comment_on_tasks")) {
                //even the settings allow to create/edit task, the client can only create their own project's tasks
                return $this->is_clients_project;
            }
        }
    }

    private function can_view_milestones() {
        if ($this->login_user->user_type == "staff") {
            if ($this->can_manage_all_projects()) {
                return true;
            } else {
                //check is user a project member
                return $this->is_user_a_project_member;
            }
        } else {
            //check settings for client's project permission
            if (get_setting("client_can_view_milestones")) {
                //even the settings allow to view milestones, the client can only create their own project's milestones
                return $this->is_clients_project;
            }
        }
    }

    private function can_create_milestones() {
        if ($this->login_user->user_type == "staff") {
            if ($this->can_manage_all_projects()) {
                return true;
            } else if (get_array_value($this->login_user->permissions, "can_create_milestones") == "1") {
                //check is user a project member
                return $this->is_user_a_project_member;
            }
        }
    }

    private function can_edit_milestones() {
        if ($this->login_user->user_type == "staff") {
            if ($this->can_manage_all_projects()) {
                return true;
            } else if (get_array_value($this->login_user->permissions, "can_edit_milestones") == "1") {
                //check is user a project member
                return $this->is_user_a_project_member;
            }
        }
    }

    private function can_delete_milestones() {
        if ($this->login_user->user_type == "staff") {
            if ($this->can_manage_all_projects()) {
                return true;
            } else if (get_array_value($this->login_user->permissions, "can_delete_milestones") == "1") {
                //check is user a project member
                return $this->is_user_a_project_member;
            }
        }
    }

    private function can_delete_files($uploaded_by = 0) {
        if ($this->login_user->user_type == "staff") {
            if ($this->can_manage_all_projects()) {
                return true;
            } else if (get_array_value($this->login_user->permissions, "can_delete_files") == "1") {
                //check is user a project member
                return $this->is_user_a_project_member;
            }
        } else {
            if (get_setting("client_can_delete_own_files_in_project") && $this->login_user->id == $uploaded_by) {
                return true;
            }
        }
    }

    private function can_view_files() {
        if ($this->login_user->user_type == "staff") {
            if ($this->can_manage_all_projects()) {
                return true;
            } else {
                //check is user a project member
                return $this->is_user_a_project_member;
            }
        } else {
            //check settings for client's project permission
            if (get_setting("client_can_view_project_files")) {
                return $this->is_clients_project;
            }
        }
    }

    private function can_add_files() {
        if ($this->login_user->user_type == "staff") {
            if ($this->can_manage_all_projects()) {
                return true;
            } else {
                //check is user a project member
                return $this->is_user_a_project_member;
            }
        } else {
            //check settings for client's project permission
            if (get_setting("client_can_add_project_files")) {
                return $this->is_clients_project;
            }
        }
    }

    private function can_comment_on_files() {
        if ($this->login_user->user_type == "staff") {
            if ($this->can_manage_all_projects()) {
                return true;
            } else {
                //check is user a project member
                return $this->is_user_a_project_member;
            }
        } else {
            //check settings for client's project permission
            if (get_setting("client_can_comment_on_files")) {
                //even the settings allow to create/edit task, the client can only comment on their own project's files
                return $this->is_clients_project;
            }
        }
    }

    private function can_view_gantt() {
        //check gantt module
        if (get_setting("module_gantt")) {
            if ($this->login_user->user_type == "staff") {
                if ($this->can_manage_all_projects()) {
                    return true;
                } else {
                    //check is user a project member
                    return $this->is_user_a_project_member;
                }
            } else {
                //check settings for client's project permission
                if (get_setting("client_can_view_gantt")) {
                    //even the settings allow to view gantt, the client can only view on their own project's gantt
                    return $this->is_clients_project;
                }
            }
        }
    }

    /* load the project settings into ci settings */

    private function init_project_settings($project_id) {
        $settings = $this->Project_settings_model->get_all_where(array("project_id" => $project_id))->getResult();
        foreach ($settings as $setting) {
            config('Rise')->app_settings_array[$setting->setting_name] = $setting->setting_value;
        }
    }

    private function can_view_timesheet($project_id = 0, $show_all_personal_timesheets = false) {
        if (!get_setting("module_project_timesheet")) {
            return false;
        }

        if ($this->login_user->user_type == "staff") {
            if ($this->can_manage_all_projects()) {
                return true;
            } else {


                if ($project_id) {
                    //check is user a project member
                    return $this->is_user_a_project_member;
                } else {
                    $access_info = $this->get_access_info("timesheet_manage_permission");

                    if ($access_info->access_type) {
                        return true;
                    } else if (count($access_info->allowed_members)) {
                        return true;
                    } else if ($show_all_personal_timesheets) {
                        return true;
                    }
                }
            }
        } else {
            //check settings for client's project permission
            if (get_setting("client_can_view_timesheet")) {
                //even the settings allow to view gantt, the client can only view on their own project's gantt
                return $this->is_clients_project;
            }
        }
    }

    /* load project view */

    function index() {
        app_redirect("projects/all_projects");
    }

    function all_projects($status = "") {
        $view_data['project_labels_dropdown'] = json_encode($this->make_labels_dropdown("project", "", true));

        $view_data["can_create_projects"] = $this->can_create_projects();

        $view_data["custom_field_headers"] = $this->Custom_fields_model->get_custom_field_headers_for_table("projects", $this->login_user->is_admin, $this->login_user->user_type);
        $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("projects", $this->login_user->is_admin, $this->login_user->user_type);

        $view_data["status"] = clean_data($status);

        if ($this->login_user->user_type === "staff") {
            $view_data["can_edit_projects"] = $this->can_edit_projects();
            $view_data["can_delete_projects"] = $this->can_delete_projects();

            return $this->template->rander("projects/index", $view_data);
        } else {
            $view_data['client_id'] = $this->login_user->client_id;
            $view_data['page_type'] = "full";
            return $this->template->rander("clients/projects/index", $view_data);
        }
    }

    /* load project  add/edit modal */

    function modal_form() {
        $project_id = $this->request->getPost('id');
        $client_id = $this->request->getPost('client_id');

        if ($project_id) {
            if (!$this->can_edit_projects($project_id)) {
                app_redirect("forbidden");
            }
        } else {
            if (!$this->can_create_projects()) {
                app_redirect("forbidden");
            }
        }


        $view_data["client_id"] = $client_id;
        $view_data['model_info'] = $this->Projects_model->get_one($project_id);
        if ($client_id) {
            $view_data['model_info']->client_id = $client_id;
        }

        //check if it's from estimate. if so, then prepare for project
        $estimate_id = $this->request->getPost('estimate_id');
        if ($estimate_id) {
            $view_data['model_info']->estimate_id = $estimate_id;
        }

        //check if it's from order. If so, then prepare for project
        $order_id = $this->request->getPost('order_id');
        if ($order_id) {
            $view_data['model_info']->order_id = $order_id;
        }

        $view_data["custom_fields"] = $this->Custom_fields_model->get_combined_details("projects", $view_data['model_info']->id, $this->login_user->is_admin, $this->login_user->user_type)->getResult();

        $view_data['clients_dropdown'] = $this->_get_clients_dropdown_with_permission();

        $view_data['label_suggestions'] = $this->make_labels_dropdown("project", $view_data['model_info']->labels);

        return $this->template->view('projects/modal_form', $view_data);
    }

    //get clients dropdown
    private function _get_clients_dropdown_with_permission() {
        $clients_dropdown = array();

        if ($this->login_user->is_admin || get_array_value($this->login_user->permissions, "client")) {
            $access_client = $this->get_access_info("client");
            $clients = $this->Clients_model->get_details(array("show_own_clients_only_user_id" => $this->show_own_clients_only_user_id(), "client_groups" => $access_client->allowed_client_groups))->getResult();
            foreach ($clients as $client) {
                $clients_dropdown[$client->id] = $client->company_name;
            }
        }

        return $clients_dropdown;
    }

    /* insert or update a project */

    function save() {

        $id = $this->request->getPost('id');

        if ($id) {
            if (!$this->can_edit_projects($id)) {
                app_redirect("forbidden");
            }
        } else {
            if (!$this->can_create_projects()) {
                app_redirect("forbidden");
            }
        }

        $this->validate_submitted_data(array(
            "title" => "required"
        ));

        $estimate_id = $this->request->getPost('estimate_id');
        $status = $this->request->getPost('status');
        $order_id = $this->request->getPost('order_id');
        $project_type = $this->request->getPost('project_type');

        $data = array(
            "title" => $this->request->getPost('title'),
            "description" => $this->request->getPost('description'),
            "client_id" => ($project_type === "internal_project") ? 0 : $this->request->getPost('client_id'),
            "start_date" => $this->request->getPost('start_date'),
            "deadline" => $this->request->getPost('deadline'),
            "project_type" => $project_type,
            "price" => unformat_currency($this->request->getPost('price')),
            "labels" => $this->request->getPost('labels'),
            "status" => $status ? $status : "open",
            "estimate_id" => $estimate_id,
            "order_id" => $order_id
        );

        if (!$id) {
            $data["created_date"] = get_current_utc_time();
            $data["created_by"] = $this->login_user->id;
        }


        //created by client? overwrite the client id for safety
        if ($this->login_user->user_type === "clinet") {
            $data["client_id"] = $this->login_user->client_id;
        }


        $data = clean_data($data);

        //set null value after cleaning the data
        if (!$data["start_date"]) {
            $data["start_date"] = NULL;
        }

        if (!$data["deadline"]) {
            $data["deadline"] = NULL;
        }

        $save_id = $this->Projects_model->ci_save($data, $id);
        if ($save_id) {

            save_custom_fields("projects", $save_id, $this->login_user->is_admin, $this->login_user->user_type);

            //send notification
            if ($status == "completed") {
                log_notification("project_completed", array("project_id" => $save_id));
            }

            if (!$id) {

                if ($this->login_user->user_type === "staff") {
                    //this is a new project and created by team members
                    //add default project member after project creation
                    $data = array(
                        "project_id" => $save_id,
                        "user_id" => $this->login_user->id,
                        "is_leader" => 1
                    );
                    $this->Project_members_model->save_member($data);
                }

                //created from estimate? save the project id
                if ($estimate_id) {
                    $data = array("project_id" => $save_id);
                    $this->Estimates_model->ci_save($data, $estimate_id);
                }

                //created from order? save the project id
                if ($order_id) {
                    $data = array("project_id" => $save_id);
                    $this->Orders_model->ci_save($data, $order_id);
                }

                log_notification("project_created", array("project_id" => $save_id));
            }
            echo json_encode(array("success" => true, "data" => $this->_row_data($save_id), 'id' => $save_id, 'message' => app_lang('record_saved')));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
        }
    }

    /* Show a modal to clone a project */

    function clone_project_modal_form() {

        $project_id = $this->request->getPost('id');

        if (!$this->can_create_projects()) {
            app_redirect("forbidden");
        }


        $view_data['model_info'] = $this->Projects_model->get_one($project_id);

        $view_data['clients_dropdown'] = $this->Clients_model->get_dropdown_list(array("company_name"), "id", array("is_lead" => 0));

        $view_data['label_suggestions'] = $this->make_labels_dropdown("project", $view_data['model_info']->labels);

        $view_data["custom_fields"] = $this->Custom_fields_model->get_combined_details("projects", $view_data['model_info']->id, 1, "staff")->getResult(); //we have to keep this regarding as an admin user because non-admin user also can acquire the access to clone a project

        return $this->template->view('projects/clone_project_modal_form', $view_data);
    }

    /* create a new project from another project */

    function save_cloned_project() {

        ini_set('max_execution_time', 300); //300 seconds 

        $project_id = $this->request->getPost('project_id');
        $project_start_date = $this->request->getPost('start_date');

        if (!$this->can_create_projects()) {
            app_redirect("forbidden");
        }

        $this->validate_submitted_data(array(
            "title" => "required"
        ));

        $copy_same_assignee_and_collaborators = $this->request->getPost("copy_same_assignee_and_collaborators");
        $copy_milestones = $this->request->getPost("copy_milestones");
        $change_the_milestone_dates_based_on_project_start_date = $this->request->getPost("change_the_milestone_dates_based_on_project_start_date");
        $move_all_tasks_to_to_do = $this->request->getPost("move_all_tasks_to_to_do");
        $copy_tasks_start_date_and_deadline = $this->request->getPost("copy_tasks_start_date_and_deadline");
        $change_the_tasks_start_date_and_deadline_based_on_project_start_date = $this->request->getPost("change_the_tasks_start_date_and_deadline_based_on_project_start_date");
        $project_type = $this->request->getPost('project_type');

        //prepare new project data
        $now = get_current_utc_time();
        $data = array(
            "title" => $this->request->getPost('title'),
            "description" => $this->request->getPost('description'),
            "client_id" => ($project_type === "internal_project") ? 0 : $this->request->getPost('client_id'),
            "start_date" => $project_start_date,
            "deadline" => $this->request->getPost('deadline'),
            "project_type" => $project_type,
            "price" => unformat_currency($this->request->getPost('price')),
            "created_date" => $now,
            "created_by" => $this->login_user->id,
            "labels" => $this->request->getPost('labels'),
            "status" => "open",
        );

        if (!$data["start_date"]) {
            $data["start_date"] = NULL;
        }

        if (!$data["deadline"]) {
            $data["deadline"] = NULL;
        }


        //add new project
        $new_project_id = $this->Projects_model->ci_save($data);

        //old project info
        $old_project_info = $this->Projects_model->get_one($project_id);

        //add milestones
        //when the new milestones will be created the ids will be different. so, we have to convert the milestone ids. 
        $milestones_array = array();

        if ($copy_milestones) {
            $milestones = $this->Milestones_model->get_all_where(array("project_id" => $project_id, "deleted" => 0))->getResult();
            foreach ($milestones as $milestone) {
                $old_milestone_id = $milestone->id;

                //prepare new milestone data. remove id from existing data
                $milestone->project_id = $new_project_id;
                $milestone_data = (array) $milestone;
                unset($milestone_data["id"]);

                //add new milestone and keep a relation with new id and old id
                $milestones_array[$old_milestone_id] = $this->Milestones_model->ci_save($milestone_data);
            }
        } else if ($change_the_milestone_dates_based_on_project_start_date && $old_project_info->start_date && $project_start_date) {
            $milestones = $this->Milestones_model->get_all_where(array("project_id" => $project_id, "deleted" => 0))->getResult();
            foreach ($milestones as $milestone) {
                $old_milestone_id = $milestone->id;

                //prepare new milestone data. remove id from existing data
                $milestone->project_id = $new_project_id;

                $old_project_start_date = $old_project_info->start_date;
                $old_milestone_due_date = $milestone->due_date;

                $milestone_due_date_day_diff = get_date_difference_in_days($old_milestone_due_date, $old_project_start_date);
                $milestone->due_date = add_period_to_date($project_start_date, $milestone_due_date_day_diff, "days");

                $milestone_data = (array) $milestone;
                unset($milestone_data["id"]);

                //add new milestone and keep a relation with new id and old id
                $milestones_array[$old_milestone_id] = $this->Milestones_model->ci_save($milestone_data);
            }
        }

        //we'll keep all new task ids vs old task ids. by this way, we'll add the checklist easily 
        $task_ids = array();

        //add tasks
        //first, save tasks whose are not sub tasks 
        $tasks = $this->Tasks_model->get_all_where(array("project_id" => $project_id, "deleted" => 0, "parent_task_id" => 0))->getResult();
        foreach ($tasks as $task) {
            $task_data = $this->_prepare_new_task_data_on_cloning_project($new_project_id, $milestones_array, $task, $copy_same_assignee_and_collaborators, $copy_tasks_start_date_and_deadline, $move_all_tasks_to_to_do, $change_the_tasks_start_date_and_deadline_based_on_project_start_date, $old_project_info, $project_start_date);

            //add new task
            $new_taks_id = $this->Tasks_model->ci_save($task_data);

            //bind old id with new
            $task_ids[$task->id] = $new_taks_id;

            //save custom fields of task
            $this->_save_custom_fields_on_cloning_project($task, $new_taks_id);
        }

        //secondly, save sub tasks
        $tasks = $this->Tasks_model->get_all_where(array("project_id" => $project_id, "deleted" => 0, "parent_task_id !=" => 0))->getResult();
        foreach ($tasks as $task) {
            $task_data = $this->_prepare_new_task_data_on_cloning_project($new_project_id, $milestones_array, $task, $copy_same_assignee_and_collaborators, $copy_tasks_start_date_and_deadline, $move_all_tasks_to_to_do, $change_the_tasks_start_date_and_deadline_based_on_project_start_date, $old_project_info, $project_start_date);
            //add parent task
            $task_data["parent_task_id"] = $task_ids[$task->parent_task_id];

            //add new task
            $new_taks_id = $this->Tasks_model->ci_save($task_data);

            //bind old id with new
            $task_ids[$task->id] = $new_taks_id;

            //save custom fields of task
            $this->_save_custom_fields_on_cloning_project($task, $new_taks_id);
        }

        //save task dependencies
        $tasks = $this->Tasks_model->get_all_tasks_where_have_dependency($project_id)->getResult();
        foreach ($tasks as $task) {
            if (array_key_exists($task->id, $task_ids)) {
                //save blocked by tasks 
                if ($task->blocked_by) {
                    //find the newly created tasks
                    $new_blocked_by_tasks = "";
                    $blocked_by_tasks_array = explode(',', $task->blocked_by);
                    foreach ($blocked_by_tasks_array as $blocked_by_task) {
                        if (array_key_exists($blocked_by_task, $task_ids)) {
                            if ($new_blocked_by_tasks) {
                                $new_blocked_by_tasks .= "," . $task_ids[$blocked_by_task];
                            } else {
                                $new_blocked_by_tasks = $task_ids[$blocked_by_task];
                            }
                        }
                    }

                    //update newly created task
                    if ($new_blocked_by_tasks) {
                        $blocked_by_task_data = array("blocked_by" => $new_blocked_by_tasks);
                        $this->Tasks_model->ci_save($blocked_by_task_data, $task_ids[$task->id]);
                    }
                }

                //save blocking tasks 
                if ($task->blocking) {
                    //find the newly created tasks
                    $new_blocking_tasks = "";
                    $blocking_tasks_array = explode(',', $task->blocking);
                    foreach ($blocking_tasks_array as $blocking_task) {
                        if (array_key_exists($blocking_task, $task_ids)) {
                            if ($new_blocking_tasks) {
                                $new_blocking_tasks .= "," . $task_ids[$blocking_task];
                            } else {
                                $new_blocking_tasks = $task_ids[$blocking_task];
                            }
                        }
                    }

                    //update newly created task
                    if ($new_blocking_tasks) {
                        $blocking_task_data = array("blocking" => $new_blocking_tasks);
                        $this->Tasks_model->ci_save($blocking_task_data, $task_ids[$task->id]);
                    }
                }
            }
        }

        //add project members
        $project_members = $this->Project_members_model->get_all_where(array("project_id" => $project_id, "deleted" => 0))->getResult();

        foreach ($project_members as $project_member) {
            //prepare new project member data. remove id from existing data
            $project_member->project_id = $new_project_id;
            $project_member_data = (array) $project_member;
            unset($project_member_data["id"]);

            $project_member_data["user_id"] = $project_member->user_id;

            $this->Project_members_model->save_member($project_member_data);
        }

        //add check lists
        $check_lists = $this->Checklist_items_model->get_all_checklist_of_project($project_id)->getResult();
        foreach ($check_lists as $list) {
            if (array_key_exists($list->task_id, $task_ids)) {
                $checklist_data = array(
                    "title" => $list->title,
                    "task_id" => $task_ids[$list->task_id],
                    "is_checked" => 0
                );

                $this->Checklist_items_model->ci_save($checklist_data);
            }
        }

        $project_settings = $this->Project_settings_model->get_details(array("project_id" => $project_id))->getResult();
        foreach ($project_settings as $project_setting) {
            $setting = $project_setting->setting_name;
            $value = $project_setting->setting_value;
            if (!$value) {
                $value = "";
            }

            $this->Project_settings_model->save_setting($new_project_id, $setting, $value);
        }

        if ($new_project_id) {
            //save custom fields of project
            save_custom_fields("projects", $new_project_id, 1, "staff"); //we have to keep this regarding as an admin user because non-admin user also can acquire the access to clone a project

            log_notification("project_created", array("project_id" => $new_project_id));

            echo json_encode(array("success" => true, 'id' => $new_project_id, 'message' => app_lang('project_cloned_successfully')));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
        }
    }

    private function _prepare_new_task_data_on_cloning_project($new_project_id, $milestones_array, $task, $copy_same_assignee_and_collaborators, $copy_tasks_start_date_and_deadline, $move_all_tasks_to_to_do, $change_the_tasks_start_date_and_deadline_based_on_project_start_date, $old_project_info, $project_start_date) {
        //prepare new task data. 
        $task->project_id = $new_project_id;
        $milestone_id = get_array_value($milestones_array, $task->milestone_id);
        $task->milestone_id = $milestone_id ? $milestone_id : "";
        $task->status = "to_do";

        if (!$copy_same_assignee_and_collaborators) {
            $task->assigned_to = "";
            $task->collaborators = "";
        }

        $task_data = (array) $task;
        unset($task_data["id"]); //remove id from existing data
        $task_data["status_changed_at"] = get_current_utc_time();

        if ($move_all_tasks_to_to_do) {
            $task_data["status"] = "to_do";
            $task_data["status_id"] = 1;
        }

        if (!$copy_tasks_start_date_and_deadline && !$change_the_tasks_start_date_and_deadline_based_on_project_start_date) {
            $task->start_date = NULL;
            $task->deadline = NULL;
        } else if ($change_the_tasks_start_date_and_deadline_based_on_project_start_date && $old_project_info->start_date && $project_start_date) {
            $old_project_start_date = $old_project_info->start_date;
            $old_task_start_date = $task->start_date;
            $old_task_end_date = $task->deadline;

            if ($old_task_start_date) {
                $start_date_day_diff = get_date_difference_in_days($old_task_start_date, $old_project_start_date);
                $task_data["start_date"] = add_period_to_date($project_start_date, $start_date_day_diff, "days");
            } else {
                $task_data["start_date"] = NULL;
            }

            if ($old_task_end_date) {
                $end_date_day_diff = get_date_difference_in_days($old_task_end_date, $old_project_start_date);
                $task_data["deadline"] = add_period_to_date($project_start_date, $end_date_day_diff, "days");
            } else {
                $task_data["deadline"] = NULL;
            }
        }

        return $task_data;
    }

    private function _save_custom_fields_on_cloning_project($task, $new_taks_id) {
        $old_custom_fields = $this->Custom_field_values_model->get_all_where(array("related_to_type" => "tasks", "related_to_id" => $task->id, "deleted" => 0))->getResult();

        //prepare new custom fields data
        foreach ($old_custom_fields as $field) {
            $field->related_to_id = $new_taks_id;

            $fields_data = (array) $field;
            unset($fields_data["id"]); //remove id from existing data
            //save custom field
            $this->Custom_field_values_model->ci_save($fields_data);
        }
    }

    /* delete a project */

    function delete() {
        $id = $this->request->getPost('id');

        if (!$this->can_delete_projects($id)) {
            app_redirect("forbidden");
        }

        if ($this->Projects_model->delete_project_and_sub_items($id)) {
            log_notification("project_deleted", array("project_id" => $id));

            try {
                app_hooks()->do_action("app_hook_data_delete", array(
                    "id" => $id,
                    "table" => get_db_prefix() . "projects"
                ));
            } catch (\Exception $ex) {
                log_message('error', '[ERROR] {exception}', ['exception' => $ex]);
            }

            echo json_encode(array("success" => true, 'message' => app_lang('record_deleted')));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('record_cannot_be_deleted')));
        }
    }

    /* list of projcts, prepared for datatable  */

    function list_data() {
        $this->access_only_team_members();

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $custom_fields = $this->Custom_fields_model->get_available_fields_for_table("projects", $this->login_user->is_admin, $this->login_user->user_type);

        $statuses = $this->request->getPost('status') ? implode(",", $this->request->getPost('status')) : "";

        $options = array(
            "statuses" => $statuses,
            "project_label" => $this->request->getPost("project_label"),
            "custom_fields" => $custom_fields,
            "deadline" => $this->request->getPost('deadline'),
            "custom_field_filter" => $this->prepare_custom_field_filter_values("projects", $this->login_user->is_admin, $this->login_user->user_type)
        );

        //only admin/ the user has permission to manage all projects, can see all projects, other team mebers can see only their own projects.
        if (!$this->can_manage_all_projects()) {
            $options["user_id"] = $this->login_user->id;
        }

        $list_data = $this->Projects_model->get_details($options)->getResult();
        $result = array();
        foreach ($list_data as $data) {
            $result[] = $this->_make_row($data, $custom_fields);
        }
        echo json_encode(array("data" => $result));
    }

    /* list of projcts, prepared for datatable  */

    function projects_list_data_of_team_member($team_member_id = 0) {
        validate_numeric_value($team_member_id);
        $this->access_only_team_members();

        $custom_fields = $this->Custom_fields_model->get_available_fields_for_table("projects", $this->login_user->is_admin, $this->login_user->user_type);

        $options = array(
            "status" => $this->request->getPost("status"),
            "custom_fields" => $custom_fields,
            "custom_field_filter" => $this->prepare_custom_field_filter_values("projects", $this->login_user->is_admin, $this->login_user->user_type)
        );

        //add can see all members projects but team members can see only ther own projects
        if (!$this->can_manage_all_projects() && $team_member_id != $this->login_user->id) {
            app_redirect("forbidden");
        }

        $options["user_id"] = $team_member_id;

        $list_data = $this->Projects_model->get_details($options)->getResult();
        $result = array();
        foreach ($list_data as $data) {
            $result[] = $this->_make_row($data, $custom_fields);
        }
        echo json_encode(array("data" => $result));
    }

    function projects_list_data_of_client($client_id = 0) {
        validate_numeric_value($client_id);

        $this->access_only_team_members_or_client_contact($client_id);

        $custom_fields = $this->Custom_fields_model->get_available_fields_for_table("projects", $this->login_user->is_admin, $this->login_user->user_type);

        $statuses = $this->request->getPost('status') ? implode(",", $this->request->getPost('status')) : "";

        $options = array(
            "client_id" => $client_id,
            "statuses" => $statuses,
            "project_label" => $this->request->getPost("project_label"),
            "custom_fields" => $custom_fields,
            "custom_field_filter" => $this->prepare_custom_field_filter_values("projects", $this->login_user->is_admin, $this->login_user->user_type)
        );

        $list_data = $this->Projects_model->get_details($options)->getResult();
        $result = array();
        foreach ($list_data as $data) {
            $result[] = $this->_make_row($data, $custom_fields);
        }
        echo json_encode(array("data" => $result));
    }

    /* return a row of project list  table */

    private function _row_data($id) {
        $custom_fields = $this->Custom_fields_model->get_available_fields_for_table("projects", $this->login_user->is_admin, $this->login_user->user_type);

        $options = array(
            "id" => $id,
            "custom_fields" => $custom_fields
        );

        $data = $this->Projects_model->get_details($options)->getRow();
        return $this->_make_row($data, $custom_fields);
    }

    /* prepare a row of project list table */

    private function _make_row($data, $custom_fields) {

        $progress = $data->total_points ? round(($data->completed_points / $data->total_points) * 100) : 0;

        $class = "bg-primary";
        if ($progress == 100) {
            $class = "progress-bar-success";
        }

        $progress_bar = "<div class='progress' title='$progress%'>
            <div  class='progress-bar $class' role='progressbar' aria-valuenow='$progress' aria-valuemin='0' aria-valuemax='100' style='width: $progress%'>
            </div>
        </div>";
        $start_date = is_date_exists($data->start_date) ? format_to_date($data->start_date, false) : "-";
        $dateline = is_date_exists($data->deadline) ? format_to_date($data->deadline, false) : "-";
        $price = $data->price ? to_currency($data->price, $data->currency_symbol) : "-";

        //has deadline? change the color of date based on status
        if (is_date_exists($data->deadline)) {
            if ($progress !== 100 && $data->status === "open" && get_my_local_time("Y-m-d") > $data->deadline) {
                $dateline = "<span class='text-danger mr5'>" . $dateline . "</span> ";
            } else if ($progress !== 100 && $data->status === "open" && get_my_local_time("Y-m-d") == $data->deadline) {
                $dateline = "<span class='text-warning mr5'>" . $dateline . "</span> ";
            }
        }

        $title = anchor(get_uri("projects/view/" . $data->id), $data->title);
        if ($data->labels_list) {
            $project_labels = make_labels_view_data($data->labels_list, true);
            $title .= "<br />" . $project_labels;
        }

        $optoins = "";
        if ($this->can_edit_projects($data->id)) {
            $optoins .= modal_anchor(get_uri("projects/modal_form"), "<i data-feather='edit' class='icon-16'></i>", array("class" => "edit", "title" => app_lang('edit_project'), "data-post-id" => $data->id));
        }

        if ($this->can_delete_projects($data->id)) {
            $optoins .= js_anchor("<i data-feather='x' class='icon-16'></i>", array('title' => app_lang('delete_project'), "class" => "delete", "data-id" => $data->id, "data-action-url" => get_uri("projects/delete"), "data-action" => "delete-confirmation"));
        }

        //show the project price to them who has permission to create projects
        if ($this->login_user->user_type == "staff" && !$this->can_create_projects()) {
            $price = "-";
        }

        $client_name = "-";
        if ($data->company_name) {
            $client_name = anchor(get_uri("clients/view/" . $data->client_id), $data->company_name);
        }

        $row_data = array(
            anchor(get_uri("projects/view/" . $data->id), $data->id),
            $title,
            $client_name,
            $price,
            $data->start_date,
            $start_date,
            $data->deadline,
            $dateline,
            $progress_bar,
            app_lang($data->status)
        );

        foreach ($custom_fields as $field) {
            $cf_id = "cfv_" . $field->id;
            $row_data[] = $this->template->view("custom_fields/output_" . $field->field_type, array("value" => $data->$cf_id));
        }

        $row_data[] = $optoins;

        return $row_data;
    }

    /* load project details view */

    function view($project_id = 0, $tab = "") {
        validate_numeric_value($project_id);
        $this->init_project_permission_checker($project_id);

        $view_data = $this->_get_project_info_data($project_id);

        $access_info = $this->get_access_info("invoice");
        $view_data["show_invoice_info"] = (get_setting("module_invoice") && $this->can_view_invoices()) ? true : false;

        $expense_access_info = $this->get_access_info("expense");
        $view_data["show_expense_info"] = (get_setting("module_expense") && $expense_access_info->access_type == "all") ? true : false;

        $access_contract = $this->get_access_info("contract");
        $view_data["show_contract_info"] = (get_setting("module_contract") && $access_contract->access_type == "all") ? true : false;

        $view_data["show_actions_dropdown"] = $this->can_create_projects();

        $view_data["show_note_info"] = (get_setting("module_note")) ? true : false;

        $view_data["show_timmer"] = get_setting("module_project_timesheet") ? true : false;

        $this->init_project_settings($project_id);
        $view_data["show_timesheet_info"] = $this->can_view_timesheet($project_id);

        $view_data["show_tasks"] = true;

        $view_data["show_gantt_info"] = $this->can_view_gantt();
        $view_data["show_milestone_info"] = $this->can_view_milestones();

        if ($this->login_user->user_type === "client") {
            $view_data["show_timmer"] = false;
            $view_data["show_tasks"] = $this->can_view_tasks();

            if (!get_setting("client_can_edit_projects")) {
                $view_data["show_actions_dropdown"] = false;
            }
        }

        $view_data["show_files"] = $this->can_view_files();

        $view_data["tab"] = clean_data($tab);

        $view_data["is_starred"] = strpos($view_data['project_info']->starred_by, ":" . $this->login_user->id . ":") ? true : false;

        $view_data['can_edit_timesheet_settings'] = $this->can_edit_timesheet_settings($project_id);
        $view_data['can_edit_slack_settings'] = $this->can_edit_slack_settings();
        $view_data["can_create_projects"] = $this->can_create_projects();

        $ticket_access_info = $this->get_access_info("ticket");
        $view_data["show_ticket_info"] = (get_setting("module_ticket") && get_setting("project_reference_in_tickets") && $ticket_access_info->access_type == "all") ? true : false;

        return $this->template->rander("projects/details_view", $view_data);
    }

    private function can_edit_timesheet_settings($project_id) {
        $this->init_project_permission_checker($project_id);
        if ($project_id && $this->login_user->user_type === "staff" && $this->can_view_timesheet($project_id)) {
            return true;
        }
    }

    private function can_edit_slack_settings() {
        if ($this->login_user->user_type === "staff" && $this->can_create_projects()) {
            return true;
        }
    }

    /* prepare project info data for reuse */

    private function _get_project_info_data($project_id) {
        $options = array(
            "id" => $project_id,
            "client_id" => $this->login_user->client_id,
        );

        if (!$this->can_manage_all_projects()) {
            $options["user_id"] = $this->login_user->id;
        }

        $project_info = $this->Projects_model->get_details($options)->getRow();
        $view_data['project_info'] = $project_info;

        if ($project_info) {
            $view_data['project_info'] = $project_info;
            $timer = $this->Timesheets_model->get_timer_info($project_id, $this->login_user->id)->getRow();
            $user_has_any_timer_except_this_project = $this->Timesheets_model->user_has_any_timer_except_this_project($project_id, $this->login_user->id);

            //disable the start timer button if the setting is disabled
            $view_data["disable_timer"] = false;
            if ($user_has_any_timer_except_this_project && !get_setting("users_can_start_multiple_timers_at_a_time")) {
                $view_data["disable_timer"] = true;
            }

            if ($timer) {
                $view_data['timer_status'] = "open";
            } else {
                $view_data['timer_status'] = "";
            }

            $view_data['project_progress'] = $project_info->total_points ? round(($project_info->completed_points / $project_info->total_points) * 100) : 0;

            return $view_data;
        } else {
            show_404();
        }
    }

    function show_my_starred_projects() {
        $view_data["projects"] = $this->Projects_model->get_starred_projects($this->login_user->id)->getResult();
        return $this->template->view('projects/star/projects_list', $view_data);
    }

    /* load project overview section */

    function overview($project_id) {
        validate_numeric_value($project_id);
        $this->access_only_team_members();
        $this->init_project_permission_checker($project_id);

        $view_data = $this->_get_project_info_data($project_id);
        $view_data["task_statuses"] = $this->Tasks_model->get_task_statistics(array("project_id" => $project_id))->task_statuses;

        $view_data['project_id'] = $project_id;
        $offset = 0;
        $view_data['offset'] = $offset;
        $view_data['activity_logs_params'] = array("log_for" => "project", "log_for_id" => $project_id, "limit" => 20, "offset" => $offset);

        $view_data["can_add_remove_project_members"] = $this->can_add_remove_project_members();
        $view_data["can_access_clients"] = $this->can_access_clients();

        $view_data['custom_fields_list'] = $this->Custom_fields_model->get_combined_details("projects", $project_id, $this->login_user->is_admin, $this->login_user->user_type)->getResult();

        //count total worked hours
        $options = array("project_id" => $project_id);

        //get allowed member ids
        $members = $this->_get_members_to_manage_timesheet();
        if ($members != "all") {
            //if user has permission to access all members, query param is not required
            $options["allowed_members"] = $members;
        }

        $info = $this->Timesheets_model->count_total_time($options);
        $view_data["total_project_hours"] = to_decimal_format($info->timesheet_total / 60 / 60);

        return $this->template->view('projects/overview', $view_data);
    }

    private function can_access_clients() {
        if (get_setting("client_can_view_tasks")) {
            if ($this->login_user->is_admin) {
                return true;
            } else if ($this->login_user->user_type == "staff" && get_array_value($this->login_user->permissions, "client") && get_array_value($this->login_user->permissions, "show_assigned_tasks_only") !== "1") {
                return true;
            }
        }
    }

    /* add-remove start mark from project */

    function add_remove_star($project_id, $type = "add") {
        if ($project_id) {
            validate_numeric_value($project_id);

            if (get_setting("disable_access_favorite_project_option_for_clients") && $this->login_user->user_type == "client") {
                app_redirect("forbidden");
            }

            $view_data["project_id"] = $project_id;

            if ($type === "add") {
                $this->Projects_model->add_remove_star($project_id, $this->login_user->id, $type = "add");
                return $this->template->view('projects/star/starred', $view_data);
            } else {
                $this->Projects_model->add_remove_star($project_id, $this->login_user->id, $type = "remove");
                return $this->template->view('projects/star/not_starred', $view_data);
            }
        }
    }

    /* load project overview section */

    function overview_for_client($project_id) {
        validate_numeric_value($project_id);
        if ($this->login_user->user_type === "client") {
            $view_data = $this->_get_project_info_data($project_id);

            $view_data['project_id'] = $project_id;

            $offset = 0;
            $view_data['offset'] = $offset;
            $view_data['show_activity'] = false;
            $view_data['show_overview'] = false;
            $view_data['activity_logs_params'] = array();

            $this->init_project_permission_checker($project_id);
            $this->init_project_settings($project_id);
            $view_data["show_timesheet_info"] = $this->can_view_timesheet($project_id);

            $options = array("project_id" => $project_id);
            $timesheet_info = $this->Timesheets_model->count_total_time($options);
            $view_data["total_project_hours"] = to_decimal_format($timesheet_info->timesheet_total / 60 / 60);

            if (get_setting("client_can_view_overview")) {
                $view_data['show_overview'] = true;
                $view_data["task_statuses"] = $this->Tasks_model->get_task_statistics(array("project_id" => $project_id))->task_statuses;

                if (get_setting("client_can_view_activity")) {
                    $view_data['show_activity'] = true;
                    $view_data['activity_logs_params'] = array("log_for" => "project", "log_for_id" => $project_id, "limit" => 20, "offset" => $offset);
                }
            }

            $view_data['custom_fields_list'] = $this->Custom_fields_model->get_combined_details("projects", $project_id, $this->login_user->is_admin, $this->login_user->user_type)->getResult();

            return $this->template->view('projects/overview_for_client', $view_data);
        }
    }

    /* load project members add/edit modal */

    function project_member_modal_form() {
        $view_data['model_info'] = $this->Project_members_model->get_one($this->request->getPost('id'));
        $project_id = $this->request->getPost('project_id') ? $this->request->getPost('project_id') : $view_data['model_info']->project_id;
        $this->init_project_permission_checker($project_id);

        if (!$this->can_add_remove_project_members()) {
            app_redirect("forbidden");
        }

        $view_data['project_id'] = $project_id;

        $view_data["view_type"] = $this->request->getPost("view_type");

        $add_user_type = $this->request->getPost("add_user_type");

        $users_dropdown = array();
        if ($add_user_type == "client_contacts") {
            if (!$this->can_access_clients()) {
                app_redirect("forbidden");
            }

            $contacts = $this->Project_members_model->get_client_contacts_of_the_project_client($project_id)->getResult();
            foreach ($contacts as $contact) {
                $users_dropdown[$contact->id] = $contact->contact_name;
            }
        } else {
            $users = $this->Project_members_model->get_rest_team_members_for_a_project($project_id)->getResult();
            foreach ($users as $user) {
                $users_dropdown[$user->id] = $user->member_name;
            }
        }

        $view_data["users_dropdown"] = $users_dropdown;
        $view_data["add_user_type"] = $add_user_type;

        return $this->template->view('projects/project_members/modal_form', $view_data);
    }

    /* add a project members  */

    function save_project_member() {
        $project_id = $this->request->getPost('project_id');

        $this->init_project_permission_checker($project_id);

        if (!$this->can_add_remove_project_members()) {
            app_redirect("forbidden");
        }

        $this->validate_submitted_data(array(
            "user_id.*" => "required"
        ));

        $user_ids = $this->request->getPost('user_id');

        $save_ids = array();
        $already_exists = false;

        if ($user_ids) {
            foreach ($user_ids as $user_id) {
                if ($user_id) {
                    $data = array(
                        "project_id" => $project_id,
                        "user_id" => $user_id
                    );

                    $save_id = $this->Project_members_model->save_member($data);
                    if ($save_id && $save_id != "exists") {
                        $save_ids[] = $save_id;
                        log_notification("project_member_added", array("project_id" => $project_id, "to_user_id" => $user_id));
                    } else if ($save_id === "exists") {
                        $already_exists = true;
                    }
                }
            }
        }


        if (!count($save_ids) && $already_exists) {
            //this member already exists.
            echo json_encode(array("success" => true, 'id' => "exists"));
        } else if (count($save_ids)) {
            $project_member_row = array();
            foreach ($save_ids as $id) {
                $project_member_row[] = $this->_project_member_row_data($id);
            }
            echo json_encode(array("success" => true, "data" => $project_member_row, 'id' => $save_id, 'message' => app_lang('record_saved')));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
        }
    }

    /* delete/undo a project members  */

    function delete_project_member() {
        $id = $this->request->getPost('id');
        $project_member_info = $this->Project_members_model->get_one($id);

        $this->init_project_permission_checker($project_member_info->project_id);
        if (!$this->can_add_remove_project_members()) {
            app_redirect("forbidden");
        }


        if ($this->request->getPost('undo')) {
            if ($this->Project_members_model->delete($id, true)) {
                echo json_encode(array("success" => true, "data" => $this->_project_member_row_data($id), "message" => app_lang('record_undone')));
            } else {
                echo json_encode(array("success" => false, app_lang('error_occurred')));
            }
        } else {
            if ($this->Project_members_model->delete($id)) {

                $project_member_info = $this->Project_members_model->get_one($id);

                log_notification("project_member_deleted", array("project_id" => $project_member_info->project_id, "to_user_id" => $project_member_info->user_id));
                echo json_encode(array("success" => true, 'message' => app_lang('record_deleted')));
            } else {
                echo json_encode(array("success" => false, 'message' => app_lang('record_cannot_be_deleted')));
            }
        }
    }

    /* list of project members, prepared for datatable  */

    function project_member_list_data($project_id = 0, $user_type = "") {
        validate_numeric_value($project_id);
        $this->access_only_team_members();
        $this->init_project_permission_checker($project_id);

        //show the message icon to client contacts list only if the user can send message to client. 
        $can_send_message_to_client = false;
        $client_message_users = get_setting("client_message_users");
        $client_message_users_array = explode(",", $client_message_users);
        if (in_array($this->login_user->id, $client_message_users_array)) {

            $can_send_message_to_client = true;
        }

        $options = array("project_id" => $project_id, "user_type" => $user_type, "show_user_wise" => true);
        $list_data = $this->Project_members_model->get_details($options)->getResult();
        $result = array();
        foreach ($list_data as $data) {
            $result[] = $this->_make_project_member_row($data, $can_send_message_to_client);
        }
        echo json_encode(array("data" => $result));
    }

    /* return a row of project member list */

    private function _project_member_row_data($id) {
        $options = array("id" => $id);
        $data = $this->Project_members_model->get_details($options)->getRow();
        return $this->_make_project_member_row($data);
    }

    /* prepare a row of project member list */

    private function _make_project_member_row($data, $can_send_message_to_client = false) {
        $member_image = "<span class='avatar avatar-sm'><img src='" . get_avatar($data->member_image) . "' alt='...'></span> ";

        if ($data->user_type == "staff") {
            $member = get_team_member_profile_link($data->user_id, $member_image);
            $member_name = get_team_member_profile_link($data->user_id, $data->member_name, array("class" => "dark strong"));
        } else {
            $member = get_client_contact_profile_link($data->user_id, $member_image);
            $member_name = get_client_contact_profile_link($data->user_id, $data->member_name, array("class" => "dark strong"));
        }

        $link = "";

        //check message module availability and show message button
        if (get_setting("module_message") && ($this->login_user->id != $data->user_id)) {
            $link = modal_anchor(get_uri("messages/modal_form/" . $data->user_id), "<i data-feather='mail' class='icon-16'></i>", array("class" => "edit", "title" => app_lang('send_message')));
        }

        //check message icon permission for client contacts
        if (!$can_send_message_to_client && $data->user_type === "client") {
            $link = "";
        }


        if ($this->can_add_remove_project_members()) {
            $delete_link = js_anchor("<i data-feather='x' class='icon-16'></i>", array('title' => app_lang('delete_member'), "class" => "delete", "data-id" => $data->id, "data-action-url" => get_uri("projects/delete_project_member"), "data-action" => "delete"));

            if (!$this->can_manage_all_projects() && ($this->login_user->id === $data->user_id)) {
                $delete_link = "";
            }
            $link .= $delete_link;
        }

        $member = '<div class="d-flex"><div class="p-2 flex-shrink-1">' . $member . '</div><div class="p-2 w-100"><div>' . $member_name . '</div><label class="text-off">' . $data->job_title . '</label></div></div>';

        return array($member, $link);
    }

    //stop timer note modal
    function stop_timer_modal_form($project_id) {
        validate_numeric_value($project_id);
        $this->access_only_team_members();

        if ($project_id) {
            $view_data["project_id"] = $project_id;
            $view_data["tasks_dropdown"] = $this->_get_timesheet_tasks_dropdown($project_id);

            $options = array(
                "project_id" => $project_id,
                "task_status_id" => 2,
                "assigned_to" => $this->login_user->id
            );

            $task_info = $this->Tasks_model->get_details($options)->getRow();

            $open_task_id = $this->request->getPost("task_id");

            $task_id = "";
            if ($open_task_id) {
                $task_id = $open_task_id;
            } else if ($task_info) {
                $task_id = $task_info->id;
            }

            $view_data["open_task_id"] = $open_task_id;
            $view_data["task_id"] = $task_id;

            return $this->template->view('projects/timesheets/stop_timer_modal_form', $view_data);
        }
    }

    private function _get_timesheet_tasks_dropdown($project_id, $return_json = false) {
        $tasks_dropdown = array("" => "-");
        $tasks_dropdown_json = array(array("id" => "", "text" => "- " . app_lang("task") . " -"));

        $show_assigned_tasks_only_user_id = $this->show_assigned_tasks_only_user_id();
        if (!$show_assigned_tasks_only_user_id) {
            $timesheet_manage_permission = get_array_value($this->login_user->permissions, "timesheet_manage_permission");
            if (!$timesheet_manage_permission || $timesheet_manage_permission === "own") {
                //show only own tasks when the permission is no/own
                $show_assigned_tasks_only_user_id = $this->login_user->id;
            }
        }

        $options = array(
            "project_id" => $project_id,
            "show_assigned_tasks_only_user_id" => $show_assigned_tasks_only_user_id
        );

        $tasks = $this->Tasks_model->get_details($options)->getResult();

        foreach ($tasks as $task) {
            $tasks_dropdown_json[] = array("id" => $task->id, "text" => $task->id . " - " . $task->title);
            $tasks_dropdown[$task->id] = $task->id . " - " . $task->title;
        }

        if ($return_json) {
            return json_encode($tasks_dropdown_json);
        } else {
            return $tasks_dropdown;
        }
    }

    /* start/stop project timer */

    function timer($project_id, $timer_status = "start") {
        validate_numeric_value($project_id);
        $this->access_only_team_members();
        $note = $this->request->getPost("note");
        $task_id = $this->request->getPost("task_id");

        $data = array(
            "project_id" => $project_id,
            "user_id" => $this->login_user->id,
            "status" => $timer_status,
            "note" => $note ? $note : "",
            "task_id" => $task_id ? $task_id : 0,
        );

        $user_has_any_timer_except_this_project = $this->Timesheets_model->user_has_any_timer_except_this_project($project_id, $this->login_user->id);

        $user_has_any_open_timer_on_this_task = false;

        if ($task_id) {
            $user_has_any_open_timer_on_this_task = $this->Timesheets_model->user_has_any_open_timer_on_this_task($task_id, $this->login_user->id);
        }

        if ($timer_status == "start" && $task_id && get_setting("task_review_workflow_enabled")) {
            $timer_task_info = $this->Tasks_model->get_one($task_id);
            $in_review_id = function_exists('get_in_review_task_status_id') ? (int) get_in_review_task_status_id() : 0;
            if ($timer_task_info && $in_review_id && (int) $timer_task_info->status_id === $in_review_id) {
                $this->response->setStatusCode(403);
                echo json_encode(array("success" => false, "message" => app_lang("cannot_start_timer_in_review")));
                return false;
            }
        }

        if ($timer_status == "start" && $user_has_any_timer_except_this_project && !get_setting("users_can_start_multiple_timers_at_a_time")) {
            app_redirect("forbidden");
        } else if ($timer_status == "start" && $user_has_any_open_timer_on_this_task) {
            app_redirect("forbidden");
        }

        $this->Timesheets_model->process_timer($data);
        if ($timer_status === "start") {
            if ($this->request->getPost("task_timer")) {
                echo modal_anchor(get_uri("projects/stop_timer_modal_form/" . $project_id), "<i data-feather='clock' class='icon-16'></i> " . app_lang('stop_timer'), array("class" => "btn btn-danger", "title" => app_lang('stop_timer'), "data-post-task_id" => $task_id));
            } else {
                $view_data = $this->_get_project_info_data($project_id);
                return $this->template->view('projects/project_timer', $view_data);
            }
        } else {
            echo json_encode(array("success" => true));
        }
    }

    /* load timesheets view for a project */

    function timesheets($project_id) {
        validate_numeric_value($project_id);

        $this->init_project_permission_checker($project_id);
        $this->init_project_settings($project_id); //since we'll check this permission project wise


        if (!$this->can_view_timesheet($project_id)) {
            app_redirect("forbidden");
        }

        $view_data['project_id'] = $project_id;

        //client can't add log or update settings
        $view_data['can_add_log'] = false;

        if ($this->login_user->user_type === "staff") {
            $view_data['can_add_log'] = true;
        }

        $view_data['project_members_dropdown'] = json_encode($this->_get_project_members_dropdown_list_for_filter($project_id));
        $view_data['tasks_dropdown'] = $this->_get_timesheet_tasks_dropdown($project_id, true);

        $view_data["custom_field_headers"] = $this->Custom_fields_model->get_custom_field_headers_for_table("timesheets", $this->login_user->is_admin, $this->login_user->user_type);
        $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("timesheets", $this->login_user->is_admin, $this->login_user->user_type);

        return $this->template->view("projects/timesheets/index", $view_data);
    }

    /* prepare project members dropdown */

    private function _get_project_members_dropdown_list_for_filter($project_id) {

        $project_members = $this->Project_members_model->get_project_members_dropdown_list($project_id)->getResult();
        $project_members_dropdown = array(array("id" => "", "text" => "- " . app_lang("member") . " -"));
        foreach ($project_members as $member) {
            $project_members_dropdown[] = array("id" => $member->user_id, "text" => $member->member_name);
        }
        return $project_members_dropdown;
    }

    /* load timelog add/edit modal */

    function timelog_modal_form() {
        $this->access_only_team_members();
        $view_data['time_format_24_hours'] = get_setting("time_format") == "24_hours" ? true : false;
        $model_info = $this->Timesheets_model->get_one($this->request->getPost('id'));
        $project_id = $this->request->getPost('project_id') ? $this->request->getPost('project_id') : $model_info->project_id;

        //set the login user as a default selected member
        if (!$model_info->user_id) {
            $model_info->user_id = $this->login_user->id;
        }

        //get related data
        $related_data = $this->_prepare_all_related_data_for_timelog($project_id);
        $show_porject_members_dropdown = get_array_value($related_data, "show_porject_members_dropdown");
        $view_data["tasks_dropdown"] = get_array_value($related_data, "tasks_dropdown");
        $view_data["project_members_dropdown"] = get_array_value($related_data, "project_members_dropdown");

        $view_data["model_info"] = $model_info;

        if ($model_info->id) {
            $show_porject_members_dropdown = false; //don't allow to edit the user on update.
        }

        $view_data["project_id"] = $project_id;
        $view_data['show_porject_members_dropdown'] = $show_porject_members_dropdown;
        $view_data["projects_dropdown"] = $this->_get_projects_dropdown();

        $view_data["custom_fields"] = $this->Custom_fields_model->get_combined_details("timesheets", $view_data['model_info']->id, $this->login_user->is_admin, $this->login_user->user_type)->getResult();

        return $this->template->view('projects/timesheets/modal_form', $view_data);
    }

    private function _prepare_all_related_data_for_timelog($project_id = 0) {
        //we have to check if any defined project exists, then go through with the project id
        $show_porject_members_dropdown = false;
        if ($project_id) {
            $tasks_dropdown = $this->_get_timesheet_tasks_dropdown($project_id, true);

            //prepare members dropdown list
            $allowed_members = $this->_get_members_to_manage_timesheet();
            $project_members = "";

            if ($allowed_members === "all") {
                $project_members = $this->Project_members_model->get_project_members_dropdown_list($project_id)->getResult(); //get all members of this project
            } else {
                $project_members = $this->Project_members_model->get_project_members_dropdown_list($project_id, $allowed_members)->getResult();
            }

            $project_members_dropdown = array();
            if ($project_members) {
                foreach ($project_members as $member) {

                    if ($member->user_id !== $this->login_user->id) {
                        $show_porject_members_dropdown = true; //user can manage other users time.
                    }

                    $project_members_dropdown[] = array("id" => $member->user_id, "text" => $member->member_name);
                }
            }
        } else {
            //we have show an empty dropdown when there is no project_id defined
            $tasks_dropdown = json_encode(array(array("id" => "", "text" => "-")));
            $project_members_dropdown = array(array("id" => "", "text" => "-"));
            $show_porject_members_dropdown = true;
        }

        return array(
            "project_members_dropdown" => $project_members_dropdown,
            "tasks_dropdown" => $tasks_dropdown,
            "show_porject_members_dropdown" => $show_porject_members_dropdown
        );
    }

    function get_all_related_data_of_selected_project_for_timelog($project_id = "") {
        validate_numeric_value($project_id);
        if ($project_id) {
            $related_data = $this->_prepare_all_related_data_for_timelog($project_id);

            echo json_encode(array(
                "project_members_dropdown" => get_array_value($related_data, "project_members_dropdown"),
                "tasks_dropdown" => json_decode(get_array_value($related_data, "tasks_dropdown"))
            ));
        }
    }

    /* insert/update a timelog */

    function save_timelog() {
        $this->access_only_team_members();
        $id = $this->request->getPost('id');

        $start_date_time = "";
        $end_date_time = "";
        $hours = "";

        $start_time = $this->request->getPost('start_time');
        $end_time = $this->request->getPost('end_time');
        $note = $this->request->getPost("note");
        $task_id = $this->request->getPost("task_id");

        if ($start_time) {
            //start time and end time mode
            //convert to 24hrs time format
            if (get_setting("time_format") != "24_hours") {
                $start_time = convert_time_to_24hours_format($start_time);
                $end_time = convert_time_to_24hours_format($end_time);
            }

            //join date with time
            $start_date_time = $this->request->getPost('start_date') . " " . $start_time;
            $end_date_time = $this->request->getPost('end_date') . " " . $end_time;

            //add time offset
            $start_date_time = convert_date_local_to_utc($start_date_time);
            $end_date_time = convert_date_local_to_utc($end_date_time);
        } else {
            //date and hour mode
            $date = $this->request->getPost("date");
            $start_date_time = $date . " 00:00:00";
            $end_date_time = $date . " 00:00:00";

            //prepare hours
            $hours = convert_humanize_data_to_hours($this->request->getPost("hours"));
            if (!$hours) {
                echo json_encode(array("success" => false, 'message' => app_lang("hour_log_time_error_message")));
                return false;
            }
        }

        $project_id = $this->request->getPost('project_id');
        $data = array(
            "project_id" => $project_id,
            "start_time" => $start_date_time,
            "end_time" => $end_date_time,
            "note" => $note ? $note : "",
            "task_id" => $task_id ? $task_id : 0,
            "hours" => $hours
        );

        //save user_id only on insert and it will not be editable
        if (!$id) {
            //insert mode
            $data["user_id"] = $this->request->getPost('user_id') ? $this->request->getPost('user_id') : $this->login_user->id;
        }

        $this->check_timelog_update_permission($id, $project_id, get_array_value($data, "user_id"));

        $save_id = $this->Timesheets_model->ci_save($data, $id);
        if ($save_id) {

            save_custom_fields("timesheets", $save_id, $this->login_user->is_admin, $this->login_user->user_type);

            echo json_encode(array("success" => true, "data" => $this->_timesheet_row_data($save_id), 'id' => $save_id, 'message' => app_lang('record_saved')));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
        }
    }

    /* delete/undo a timelog */

    function delete_timelog() {
        $this->access_only_team_members();

        $id = $this->request->getPost('id');

        $this->check_timelog_update_permission($id);

        if ($this->request->getPost('undo')) {
            if ($this->Timesheets_model->delete($id, true)) {
                echo json_encode(array("success" => true, "data" => $this->_timesheet_row_data($id), "message" => app_lang('record_undone')));
            } else {
                echo json_encode(array("success" => false, app_lang('error_occurred')));
            }
        } else {
            if ($this->Timesheets_model->delete($id)) {
                echo json_encode(array("success" => true, 'message' => app_lang('record_deleted')));
            } else {
                echo json_encode(array("success" => false, 'message' => app_lang('record_cannot_be_deleted')));
            }
        }
    }

    private function check_timelog_update_permission($log_id = null, $project_id = null, $user_id = null) {
        if ($log_id) {
            $info = $this->Timesheets_model->get_one($log_id);
            $user_id = $info->user_id;
        }

        if (!$log_id && $user_id === $this->login_user->id) { //adding own timelogs
            return true;
        }

        $members = $this->_get_members_to_manage_timesheet();

        if ($members === "all") {
            return true;
        } else if (is_array($members) && count($members) && in_array($user_id, $members)) {
            //permission: no / own / specific / specific_excluding_own
            $timesheet_manage_permission = get_array_value($this->login_user->permissions, "timesheet_manage_permission");

            if (!$timesheet_manage_permission && $log_id) { //permission: no
                app_redirect("forbidden");
            }

            if ($timesheet_manage_permission === "specific_excluding_own" && $log_id && $user_id === $this->login_user->id) { //permission: specific_excluding_own
                app_redirect("forbidden");
            }

            //permission: own / specific
            return true;
        } else if ($members === "own_project_members" || $members === "own_project_members_excluding_own") {
            if (!$project_id) { //there has $log_id or $project_id
                $project_id = $info->project_id;
            }

            if ($this->Project_members_model->is_user_a_project_member($project_id, $user_id) || $this->Project_members_model->is_user_a_project_member($project_id, $this->login_user->id)) { //check if the login user and timelog user is both on same project
                if ($members === "own_project_members") {
                    return true;
                } else if ($this->login_user->id !== $user_id) {
                    //can't edit own but can edit other user's of project
                    //no need to check own condition here for new timelogs since it's already checked before
                    return true;
                }
            }
        }

        app_redirect("forbidden");
    }

    /* list of timesheets, prepared for datatable  */

    function timesheet_list_data() {

        $project_id = $this->request->getPost("project_id");

        $this->init_project_permission_checker($project_id);
        $this->init_project_settings($project_id); //since we'll check this permission project wise


        if (!$this->can_view_timesheet($project_id, true)) {
            app_redirect("forbidden");
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $custom_fields = $this->Custom_fields_model->get_available_fields_for_table("timesheets", $this->login_user->is_admin, $this->login_user->user_type);

        $options = array(
            "project_id" => $project_id,
            "status" => "none_open",
            "user_id" => $this->request->getPost("user_id"),
            "start_date" => $this->request->getPost("start_date"),
            "end_date" => $this->request->getPost("end_date"),
            "task_id" => $this->request->getPost("task_id"),
            "client_id" => $this->request->getPost("client_id"),
            "custom_fields" => $custom_fields,
            "custom_field_filter" => $this->prepare_custom_field_filter_values("timesheets", $this->login_user->is_admin, $this->login_user->user_type)
        );

        //get allowed member ids
        $members = $this->_get_members_to_manage_timesheet();
        if ($members != "all" && $this->login_user->user_type == "staff") {
            //if user has permission to access all members, query param is not required
            //client can view all timesheet
            $options["allowed_members"] = $members;
        }

        $all_options = append_server_side_filtering_commmon_params($options);

        $result = $this->Timesheets_model->get_details($all_options);

        //by this, we can handel the server side or client side from the app table prams.
        if (get_array_value($all_options, "server_side")) {
            if (is_array($result)) {
                $list_data = get_array_value($result, "data");
            } else if (is_object($result) && method_exists($result, 'getResult')) {
                $list_data = $result->getResult();
                $result = array();
            } else {
                $list_data = array();
                $result = array();
            }
        } else {
            if (is_object($result) && method_exists($result, 'getResult')) {
                $list_data = $result->getResult();
            } else if (is_array($result)) {
                $list_data = get_array_value($result, "data");
            } else {
                $list_data = array();
            }
            $result = array();
        }

        if (!is_array($result)) {
            $result = array();
        }

        if (!is_iterable($list_data)) {
            $list_data = array();
        }

        $this->_load_tasks_for_timesheet_rows($list_data);

        $result_data = array();
        foreach ($list_data as $data) {
            $result_data[] = $this->_make_timesheet_row($data, $custom_fields);
        }

        $result["data"] = $result_data;

        echo json_encode($result);
    }

    /**
     * Phase 20: one batched Tasks_model fetch for all task_ids on the timesheet page/export.
     */
    private function _load_tasks_for_timesheet_rows($list_data) {
        $this->timesheet_tasks_by_id = array();
        if (!is_iterable($list_data)) {
            return;
        }
        $ids = array();
        foreach ($list_data as $row) {
            $tid = isset($row->task_id) ? (int) $row->task_id : 0;
            if ($tid > 0) {
                $ids[$tid] = $tid;
            }
        }
        if (!$ids) {
            return;
        }

        $options = array(
            "task_ids" => implode(",", $ids),
        );
        // Same visibility rule as Tasks list: only assigned/collab tasks when restricted
        $only = $this->show_assigned_tasks_only_user_id();
        if ($only) {
            $options["show_assigned_tasks_only_user_id"] = $only;
        }

        $result = $this->Tasks_model->get_details($options);
        $tasks = is_object($result) && method_exists($result, "getResult") ? $result->getResult() : array();
        foreach ($tasks as $task) {
            $this->timesheet_tasks_by_id[(int) $task->id] = $task;
        }
    }

    /**
     * Task columns appended after existing timesheet cells (Phase 20).
     * Blanks when no task / deleted / not permitted. Score/Archived reuse Tasks helpers.
     * Never included in summation — only Total (time) is summed.
     */
    private function _make_timesheet_task_extra_columns($timesheet_row) {
        $blank = array("-", "-", "-", "-", "-", "-", "-", "-", "-");
        $task_id = isset($timesheet_row->task_id) ? (int) $timesheet_row->task_id : 0;
        if (!$task_id) {
            return $blank;
        }
        $task = get_array_value($this->timesheet_tasks_by_id, $task_id);
        if (!$task) {
            // deleted, or hidden by show_assigned_tasks_only
            return $blank;
        }

        // Phase 21E: Score — same helpers as Tasks page / Excel (member-scoped when logger known)
        $for_user_id = isset($timesheet_row->user_id) ? (int) $timesheet_row->user_id : 0;
        $score_opts = array("compact" => true, "show_reason" => true);
        if ($for_user_id > 0) {
            $score_opts["for_user_id"] = $for_user_id;
        }
        $score = function_exists("get_task_points_badge_html")
            ? get_task_points_badge_html($task, $score_opts)
            : "-";

        $start_date = "-";
        if (!empty($task->start_date) && is_date_exists($task->start_date)) {
            $start_date = format_to_date($task->start_date, false);
        }

        $deadline_text = "-";
        if (!empty($task->deadline) && is_date_exists($task->deadline)) {
            $deadline_text = format_task_deadline_with_end_time($task->deadline, isset($task->end_time) ? $task->end_time : "");
            if (get_my_local_time("Y-m-d") > $task->deadline && (string) $task->status_id != "3") {
                $deadline_text = "<span class='text-danger'>" . $deadline_text . "</span> ";
            } else if (get_my_local_time("Y-m-d") == $task->deadline && (string) $task->status_id != "3") {
                $deadline_text = "<span class='text-warning' title='" . app_lang("task_end_time_help_text") . "'>" . $deadline_text . "</span> ";
            }
        }

        $assigned_to = "-";
        if (!empty($task->assigned_to)) {
            $image_url = get_avatar(isset($task->assigned_to_avatar) ? $task->assigned_to_avatar : "");
            $assigned_to_user = "<span class='avatar avatar-xs mr10'><img src='$image_url' alt='...'></span> " . (isset($task->assigned_to_user) ? $task->assigned_to_user : "");
            if (isset($task->user_type) && $task->user_type == "staff") {
                $assigned_to = get_team_member_profile_link($task->assigned_to, $assigned_to_user);
            } else {
                $assigned_to = get_client_contact_profile_link($task->assigned_to, $assigned_to_user);
            }
        }

        $collaborators = $this->_get_collaborators(isset($task->collaborator_list) ? $task->collaborator_list : "");
        if (!$collaborators) {
            $collaborators = "-";
        }

        $status = !empty($task->status_key_name) ? app_lang($task->status_key_name) : (isset($task->status_title) ? $task->status_title : "-");

        $created_at = "-";
        if (!empty($task->created_date) && is_date_exists($task->created_date)) {
            $created_at = format_to_date($task->created_date, false);
        }

        $archived = function_exists("get_task_gained_points_value")
            ? format_task_point_value(get_task_gained_points_value($task, $for_user_id))
            : "0";

        return array(
            $task->id,
            $score,
            $start_date,
            $deadline_text,
            $assigned_to,
            $collaborators,
            $status,
            $created_at,
            $archived,
        );
    }

    /* return a row of timesheet list  table */

    private function _timesheet_row_data($id) {
        $custom_fields = $this->Custom_fields_model->get_available_fields_for_table("timesheets", $this->login_user->is_admin, $this->login_user->user_type);

        $options = array("id" => $id, "custom_fields" => $custom_fields);
        $data = $this->Timesheets_model->get_details($options)->getRow();
        $this->_load_tasks_for_timesheet_rows($data ? array($data) : array());
        return $this->_make_timesheet_row($data, $custom_fields);
    }

    /* prepare a row of timesheet list table */

    private function _make_timesheet_row($data, $custom_fields) {
        $image_url = get_avatar($data->logged_by_avatar);
        $user = "<span class='avatar avatar-xs mr10'><img src='$image_url' alt=''></span> $data->logged_by_user";

        $start_time = $data->start_time;
        $end_time = $data->end_time;
        $project_title = anchor(get_uri("projects/view/" . $data->project_id), $data->project_title);
        $task_title = "-";
        if (!empty($data->task_id) && !empty($data->task_title)) {
            $task_title = modal_anchor(get_uri("projects/task_view"), $data->task_title, array("title" => app_lang('task_info') . " #$data->task_id", "data-post-id" => $data->task_id, "data-modal-lg" => "1"));
        }

        $client_name = "-";
        if ($data->timesheet_client_company_name) {
            $client_name = anchor(get_uri("clients/view/" . $data->timesheet_client_id), $data->timesheet_client_company_name);
        }

        $duration = convert_seconds_to_time_format($data->hours ? (round(($data->hours * 60), 0) * 60) : (abs(strtotime($end_time) - strtotime($start_time))));

        $row_data = array(
            get_team_member_profile_link($data->user_id, $user),
            $project_title,
            $client_name,
            $task_title,
            $data->start_time,
            ($data->hours || get_setting("users_can_input_only_total_hours_instead_of_period")) ? format_to_date($data->start_time) : format_to_datetime($data->start_time),
            $data->end_time,
            $data->hours ? format_to_date($data->end_time) : format_to_datetime($data->end_time),
            $duration,
            to_decimal_format(convert_time_string_to_decimal($duration)),
            $data->note
        );

        // Phase 20: task meta to the right of existing timesheet columns (not in summation)
        foreach ($this->_make_timesheet_task_extra_columns($data) as $extra) {
            $row_data[] = $extra;
        }

        foreach ($custom_fields as $field) {
            $cf_id = "cfv_" . $field->id;
            $row_data[] = $this->template->view("custom_fields/output_" . $field->field_type, array("value" => $data->$cf_id));
        }

        $options = modal_anchor(get_uri("projects/timelog_modal_form"), "<i data-feather='edit' class='icon-16'></i>", array("class" => "edit", "title" => app_lang('edit_timelog'), "data-post-id" => $data->id))
                . js_anchor("<i data-feather='x' class='icon-16'></i>", array('title' => app_lang('delete_timelog'), "class" => "delete", "data-id" => $data->id, "data-action-url" => get_uri("projects/delete_timelog"), "data-action" => "delete"));

        $timesheet_manage_permission = get_array_value($this->login_user->permissions, "timesheet_manage_permission");
        if ($data->user_id === $this->login_user->id && ($timesheet_manage_permission === "own_project_members_excluding_own" || $timesheet_manage_permission === "specific_excluding_own")) {
            $options = "";
        }

        $row_data[] = $options;

        return $row_data;
    }

    /* load timesheets summary view for a project */

    function timesheet_summary($project_id) {
        validate_numeric_value($project_id);

        $this->init_project_permission_checker($project_id);
        $this->init_project_settings($project_id); //since we'll check this permission project wise

        if (!$this->can_view_timesheet($project_id)) {
            app_redirect("forbidden");
        }



        $view_data['project_id'] = $project_id;

        $view_data['group_by_dropdown'] = json_encode(
                array(
                    array("id" => "", "text" => "- " . app_lang("group_by") . " -"),
                    array("id" => "member", "text" => app_lang("member")),
                    array("id" => "task", "text" => app_lang("task"))
        ));

        $view_data['project_members_dropdown'] = json_encode($this->_get_project_members_dropdown_list_for_filter($project_id));
        $view_data['tasks_dropdown'] = $this->_get_timesheet_tasks_dropdown($project_id, true);
        $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("timesheets", $this->login_user->is_admin, $this->login_user->user_type);

        return $this->template->view("projects/timesheets/summary_list", $view_data);
    }

    /* list of timesheets summary, prepared for datatable  */

    function timesheet_summary_list_data() {

        $project_id = $this->request->getPost("project_id");

        //client can't view all projects timesheet. project id is required.
        if (!$project_id) {
            $this->access_only_team_members();
        }

        if ($project_id) {
            $this->init_project_permission_checker($project_id);
            $this->init_project_settings($project_id); //since we'll check this permission project wise

            if (!$this->can_view_timesheet($project_id, true)) {
                app_redirect("forbidden");
            }
        }


        $group_by = $this->request->getPost("group_by");

        $options = array(
            "project_id" => $project_id,
            "status" => "none_open",
            "user_id" => $this->request->getPost("user_id"),
            "start_date" => $this->request->getPost("start_date"),
            "end_date" => $this->request->getPost("end_date"),
            "task_id" => $this->request->getPost("task_id"),
            "group_by" => $group_by,
            "client_id" => $this->request->getPost("client_id"),
            "custom_field_filter" => $this->prepare_custom_field_filter_values("timesheets", $this->login_user->is_admin, $this->login_user->user_type)
        );

        //get allowed member ids
        $members = $this->_get_members_to_manage_timesheet();
        if ($members != "all" && $this->login_user->user_type == "staff") {
            //if user has permission to access all members, query param is not required
            //client can view all timesheet
            $options["allowed_members"] = $members;
        }

        $list_data = $this->Timesheets_model->get_summary_details($options)->getResult();

        $result = array();
        foreach ($list_data as $data) {


            $member = "-";
            $task_title = "-";

            if ($group_by != "task") {
                $image_url = get_avatar($data->logged_by_avatar);
                $user = "<span class='avatar avatar-xs mr10'><img src='$image_url' alt=''></span> $data->logged_by_user";

                $member = get_team_member_profile_link($data->user_id, $user);
            }

            $project_title = anchor(get_uri("projects/view/" . $data->project_id), $data->project_title);

            if ($group_by != "member") {
                $task_title = modal_anchor(get_uri("projects/task_view"), $data->task_title, array("title" => app_lang('task_info') . " #$data->task_id", "data-post-id" => $data->task_id, "data-modal-lg" => "1"));
                if (!$data->task_title) {
                    $task_title = app_lang("not_specified");
                }
            }


            $duration = convert_seconds_to_time_format(abs($data->total_duration));

            $client_name = "-";
            if ($data->timesheet_client_company_name) {
                $client_name = anchor(get_uri("clients/view/" . $data->timesheet_client_id), $data->timesheet_client_company_name);
            }

            $result[] = array(
                $project_title,
                $client_name,
                $member,
                $task_title,
                $duration,
                to_decimal_format(convert_time_string_to_decimal($duration))
            );
        }
        echo json_encode(array("data" => $result));
    }

    /* get all projects list */

    private function _get_all_projects_dropdown_list() {
        $projects = $this->Projects_model->get_dropdown_list(array("title"));

        $projects_dropdown = array(array("id" => "", "text" => "- " . app_lang("project") . " -"));
        foreach ($projects as $id => $title) {
            $projects_dropdown[] = array("id" => $id, "text" => $title);
        }
        return $projects_dropdown;
    }

    /* get all projects list according to the login user */

    private function _get_all_projects_dropdown_list_for_timesheets_filter() {
        $options = array();

        if (!$this->can_manage_all_projects()) {
            $options["user_id"] = $this->login_user->id;
        }

        $projects = $this->Projects_model->get_details($options)->getResult();

        $projects_dropdown = array(array("id" => "", "text" => "- " . app_lang("project") . " -"));
        foreach ($projects as $project) {
            $projects_dropdown[] = array("id" => $project->id, "text" => $project->title);
        }

        return $projects_dropdown;
    }

    /*
     * admin can manage all members timesheet
     * allowed member can manage other members timesheet accroding to permission
     */

    private function _get_members_to_manage_timesheet() {
        $access_info = $this->get_access_info("timesheet_manage_permission");
        $access_type = $access_info->access_type;

        if (!$access_type || $access_type === "own") {
            return array($this->login_user->id); //permission: no / own
        } else if (($access_type === "specific" || $access_type === "specific_excluding_own") && count($access_info->allowed_members)) {
            return $access_info->allowed_members; //permission: specific / specific_excluding_own
        } else {
            return $access_type; //permission: all / own_project_members / own_project_members_excluding_own
        }
    }

    /* prepare dropdown list */

    private function _prepare_members_dropdown_for_timesheet_filter($members) {
        $where = array("user_type" => "staff");

        if ($members != "all" && is_array($members) && count($members)) {
            $where["where_in"] = array("id" => $members);
        }

        $users = $this->Users_model->get_dropdown_list(array("first_name", "last_name"), "id", $where);

        $members_dropdown = array(array("id" => "", "text" => "- " . app_lang("member") . " -"));
        foreach ($users as $id => $name) {
            $members_dropdown[] = array("id" => $id, "text" => $name);
        }
        return $members_dropdown;
    }

    /* load all time sheets view  */

    function all_timesheets() {
        $this->access_only_team_members();
        $members = $this->_get_members_to_manage_timesheet();

        $view_data['members_dropdown'] = json_encode($this->_prepare_members_dropdown_for_timesheet_filter($members));
        $view_data['projects_dropdown'] = json_encode($this->_get_all_projects_dropdown_list_for_timesheets_filter());
        $view_data['clients_dropdown'] = json_encode($this->_get_clients_dropdown());

        $view_data["custom_field_headers"] = $this->Custom_fields_model->get_custom_field_headers_for_table("timesheets", $this->login_user->is_admin, $this->login_user->user_type);
        $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("timesheets", $this->login_user->is_admin, $this->login_user->user_type);

        return $this->template->rander("projects/timesheets/all_timesheets", $view_data);
    }

    /**
     * Phase 21: read POST/GET safely (CLI tests may have no request service).
     */
    private function _tg_input($key) {
        if ($this->request) {
            $v = $this->request->getPost($key);
            if ($v === null || $v === "") {
                $v = $this->request->getGet($key);
            }
            if ($v !== null && $v !== "") {
                return $v;
            }
        }
        if (isset($_POST[$key]) && $_POST[$key] !== "") {
            return $_POST[$key];
        }
        if (isset($_GET[$key]) && $_GET[$key] !== "") {
            return $_GET[$key];
        }
        return "";
    }

    /**
     * Phase 21D: trim labels for Project / Client / Task / member display.
     */
    private function _tg_trim($value) {
        return trim((string) $value);
    }

    /**
     * Phase 21: shared filter options for grouped timesheet Details.
     * Own/specific timesheet permission restricts member_id so Level1/Excel match screen.
     */
    private function _timesheet_grouped_filter_options() {
        $options = array(
            "created_from" => $this->_tg_input("start_date"),
            "created_to" => $this->_tg_input("end_date"),
            "project_id" => $this->_tg_input("project_id"),
            "client_id" => $this->_tg_input("client_id"),
            "member_id" => $this->_tg_input("user_id"),
            "search" => $this->_tg_input("search"),
        );
        $only = $this->show_assigned_tasks_only_user_id();
        if ($only) {
            $options["show_assigned_tasks_only_user_id"] = $only;
        }

        // Restrict to members the viewer may manage/see (own / specific)
        $allowed = $this->_get_members_to_manage_timesheet();
        if (is_array($allowed) && $allowed) {
            $allowed_ids = array_values(array_unique(array_map("intval", $allowed)));
            $options["allowed_member_ids"] = $allowed_ids;
            $mid = (int) $options["member_id"];
            if ($mid > 0 && !in_array($mid, $allowed_ids, true)) {
                // Asking for a member outside permission → empty result set
                $options["member_id"] = -1;
            } else if ($mid <= 0 && count($allowed_ids) === 1) {
                // Own-only: only this member's tasks (same as screen expand)
                $options["member_id"] = $allowed_ids[0];
            }
        }
        return $options;
    }

    private function _timesheet_grouped_count_members_from_raw($assignee_ids, $collab_raw, $member_filter = 0) {
        $ids = array();
        if ($assignee_ids) {
            foreach (explode(",", $assignee_ids) as $id) {
                $id = (int) $id;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }
        if ($collab_raw) {
            foreach (explode(",", $collab_raw) as $part) {
                // collaborators stored as "1,2,3" possibly concatenated from multiple tasks
                foreach (explode(",", $part) as $id) {
                    $id = (int) trim($id);
                    if ($id > 0) {
                        $ids[$id] = $id;
                    }
                }
            }
        }
        $member_filter = (int) $member_filter;
        if ($member_filter > 0) {
            return isset($ids[$member_filter]) ? 1 : 0;
        }
        return count($ids);
    }

    /**
     * Phase 21 Level 1 — project cards (one aggregate query).
     */
    function timesheet_grouped_projects() {
        $this->access_only_team_members();
        if (!$this->can_view_timesheet(0, true)) {
            echo json_encode(array("success" => false, "message" => app_lang("forbidden")));
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $options = $this->_timesheet_grouped_filter_options();
        $rows = $this->Timesheets_model->get_grouped_projects_by_task_created($options);
        $member_filter = (int) get_array_value($options, "member_id");

        $data = array();
        foreach ($rows as $row) {
            $member_count = $this->_timesheet_grouped_count_members_from_raw($row->assignee_ids, $row->collab_raw, $member_filter);
            if ($member_filter <= 0 && !empty($row->unassigned_task_count) && (int) $row->unassigned_task_count > 0) {
                $member_count += 1;
            }
            $seconds = (int) $row->total_seconds;
            if ($seconds < 0) {
                $seconds = 0;
            }
            $data[] = array(
                "project_id" => (int) $row->project_id,
                "project_title" => $this->_tg_trim($row->project_title),
                "client_name" => $row->client_name ? $this->_tg_trim($row->client_name) : "",
                "task_count" => (int) $row->task_count,
                "member_count" => (int) $member_count,
                "total_seconds" => $seconds,
                "total_time" => convert_seconds_to_time_format($seconds),
            );
        }

        echo json_encode(array("success" => true, "data" => $data));
    }

    /**
     * Phase 22 Level 1 — member cards (one aggregate query + batched points/users).
     */
    function timesheet_grouped_root_members() {
        $this->access_only_team_members();
        if (!$this->can_view_timesheet(0, true)) {
            echo json_encode(array("success" => false, "message" => app_lang("forbidden")));
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $options = $this->_timesheet_grouped_filter_options();
        $allowed = $this->_get_members_to_manage_timesheet();
        $allowed_map = null;
        if (is_array($allowed)) {
            $allowed_map = array_fill_keys(array_map("intval", $allowed), true);
        }

        $rows = $this->Timesheets_model->get_grouped_members_by_task_created($options);
        $user_ids = array();
        foreach ($rows as $row) {
            $uid = (int) $row->user_id;
            if ($uid <= 0) {
                continue;
            }
            if ($allowed_map !== null && !isset($allowed_map[$uid])) {
                continue;
            }
            $user_ids[$uid] = $uid;
        }

        // Points: one query — each member's own award shares on filtered tasks (never double-count)
        $points_by_user = array();
        if ($user_ids) {
            $db = db_connect("default");
            $awards_table = $db->prefixTable("task_point_awards");
            $tasks_table = $db->prefixTable("tasks");
            $projects_table = $db->prefixTable("projects");
            $where = " a.deleted=0 AND t.deleted=0 AND p.deleted=0 AND a.user_id IN (" . implode(",", $user_ids) . ") ";
            $from = get_array_value($options, "created_from");
            $to = get_array_value($options, "created_to");
            if ($from && $to) {
                $where .= " AND t.created_date BETWEEN " . $db->escape($from) . " AND " . $db->escape($to);
            } else if ($from) {
                $where .= " AND t.created_date >= " . $db->escape($from);
            } else if ($to) {
                $where .= " AND t.created_date <= " . $db->escape($to);
            }
            $project_id = (int) get_array_value($options, "project_id");
            if ($project_id > 0) {
                $where .= " AND t.project_id=$project_id";
            }
            $client_id = (int) get_array_value($options, "client_id");
            if ($client_id > 0) {
                $where .= " AND p.client_id=$client_id";
            }
            $sql = "SELECT a.user_id, SUM(a.earned_points) AS pts
                    FROM $awards_table a
                    INNER JOIN $tasks_table t ON t.id=a.task_id
                    INNER JOIN $projects_table p ON p.id=t.project_id
                    WHERE $where
                    GROUP BY a.user_id";
            foreach ($db->query($sql)->getResult() as $pr) {
                $points_by_user[(int) $pr->user_id] = (float) $pr->pts;
            }
        }

        $users_map = array();
        if ($user_ids) {
            $db = db_connect("default");
            $users_table = $db->prefixTable("users");
            foreach ($db->query("SELECT id, first_name, last_name, image FROM $users_table WHERE id IN (" . implode(",", $user_ids) . ")")->getResult() as $u) {
                $users_map[(int) $u->id] = $u;
            }
        }

        $data = array();
        foreach ($rows as $row) {
            $uid = (int) $row->user_id;
            if ($uid <= 0 || ($allowed_map !== null && !isset($allowed_map[$uid]))) {
                continue;
            }
            $u = get_array_value($users_map, $uid);
            $name = $u ? $this->_tg_trim($u->first_name . " " . $u->last_name) : ("#" . $uid);
            $seconds = (int) $row->total_seconds;
            if ($seconds < 0) {
                $seconds = 0;
            }
            $pts = isset($points_by_user[$uid]) ? $points_by_user[$uid] : 0.0;
            $data[] = array(
                "user_id" => $uid,
                "name" => $name,
                "avatar" => $u ? get_avatar($u->image) : get_avatar(""),
                "project_count" => (int) $row->project_count,
                "task_count" => (int) $row->task_count,
                "total_seconds" => $seconds,
                "total_time" => convert_seconds_to_time_format($seconds),
                "points_earned" => $pts,
                "points_earned_label" => function_exists("format_task_point_value") ? format_task_point_value($pts) : (string) $pts,
            );
        }

        usort($data, function ($a, $b) {
            return strcasecmp($a["name"], $b["name"]);
        });

        // Unassigned bucket last (only when not member-filtered)
        $member_filter = (int) get_array_value($options, "member_id");
        if ($member_filter <= 0 && $allowed_map === null) {
            $un = $this->Timesheets_model->get_grouped_unassigned_stats_by_task_created($options);
            if ($un && (int) $un->task_count > 0) {
                $seconds = (int) $un->total_seconds;
                if ($seconds < 0) {
                    $seconds = 0;
                }
                $data[] = array(
                    "user_id" => 0,
                    "name" => app_lang("unassigned") ?: "Unassigned",
                    "avatar" => get_avatar(""),
                    "project_count" => (int) $un->project_count,
                    "task_count" => (int) $un->task_count,
                    "total_seconds" => $seconds,
                    "total_time" => convert_seconds_to_time_format($seconds),
                    "points_earned" => 0,
                    "points_earned_label" => function_exists("format_task_point_value") ? format_task_point_value(0) : "0",
                );
            }
        }

        echo json_encode(array("success" => true, "data" => $data));
    }

    /**
     * Phase 22 Level 2 — projects for one member (reuses project aggregate with member_id).
     */
    function timesheet_grouped_member_projects() {
        $this->access_only_team_members();
        $user_id = (int) $this->_tg_input("user_id");
        if (!$this->can_view_timesheet(0, true)) {
            echo json_encode(array("success" => false, "message" => app_lang("forbidden")));
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $options = $this->_timesheet_grouped_filter_options();
        $allowed = $this->_get_members_to_manage_timesheet();
        if (is_array($allowed)) {
            $allowed_ids = array_map("intval", $allowed);
            if ($user_id > 0 && !in_array($user_id, $allowed_ids, true)) {
                echo json_encode(array("success" => true, "data" => array(), "project_count" => 0, "task_count" => 0));
                return;
            }
        }

        // Unassigned: tasks with no participants, grouped by project
        if ($user_id === 0) {
            $options["member_id"] = null;
            // Load tasks and filter to unassigned only
            $tasks = $this->Timesheets_model->get_grouped_tasks_for_project($options);
            $by_project = array();
            $task_ids = array();
            foreach ($tasks as $task) {
                $participants = function_exists("get_task_participants") ? get_task_participants($task) : array();
                if ($participants) {
                    continue;
                }
                $pid = (int) $task->project_id;
                if (!isset($by_project[$pid])) {
                    $by_project[$pid] = array(
                        "project_id" => $pid,
                        "project_title" => $this->_tg_trim(isset($task->project_title) ? $task->project_title : ""),
                        "client_name" => $this->_tg_trim(isset($task->client_name) ? $task->client_name : ""),
                        "task_ids" => array(),
                    );
                }
                $by_project[$pid]["task_ids"][(int) $task->id] = (int) $task->id;
                $task_ids[(int) $task->id] = (int) $task->id;
            }
            $time_rows = $this->Timesheets_model->get_time_seconds_by_task_and_user(array_keys($task_ids), 0);
            $time_by_task = array();
            foreach ($time_rows as $tr) {
                $tid = (int) $tr->task_id;
                $time_by_task[$tid] = (isset($time_by_task[$tid]) ? $time_by_task[$tid] : 0) + (int) $tr->total_seconds;
            }
            $data = array();
            $total_tasks = 0;
            foreach ($by_project as $pid => $info) {
                $seconds = 0;
                foreach ($info["task_ids"] as $tid) {
                    $seconds += isset($time_by_task[$tid]) ? (int) $time_by_task[$tid] : 0;
                }
                if ($seconds < 0) {
                    $seconds = 0;
                }
                $tc = count($info["task_ids"]);
                $total_tasks += $tc;
                $data[] = array(
                    "project_id" => $pid,
                    "project_title" => $info["project_title"],
                    "client_name" => $info["client_name"],
                    "task_count" => $tc,
                    "total_seconds" => $seconds,
                    "total_time" => convert_seconds_to_time_format($seconds),
                    "points_earned" => 0,
                    "points_earned_label" => function_exists("format_task_point_value") ? format_task_point_value(0) : "0",
                );
            }
            usort($data, function ($a, $b) {
                return strcasecmp($a["project_title"], $b["project_title"]);
            });
            echo json_encode(array("success" => true, "data" => $data, "project_count" => count($data), "task_count" => $total_tasks));
            return;
        }

        $options["member_id"] = $user_id;
        $rows = $this->Timesheets_model->get_grouped_projects_by_task_created($options);

        // Points per project for this member (one query)
        $points_by_project = array();
        $db = db_connect("default");
        $awards_table = $db->prefixTable("task_point_awards");
        $tasks_table = $db->prefixTable("tasks");
        $projects_table = $db->prefixTable("projects");
        $where = " a.deleted=0 AND t.deleted=0 AND p.deleted=0 AND a.user_id=$user_id ";
        $from = get_array_value($options, "created_from");
        $to = get_array_value($options, "created_to");
        if ($from && $to) {
            $where .= " AND t.created_date BETWEEN " . $db->escape($from) . " AND " . $db->escape($to);
        } else if ($from) {
            $where .= " AND t.created_date >= " . $db->escape($from);
        } else if ($to) {
            $where .= " AND t.created_date <= " . $db->escape($to);
        }
        $project_filter = (int) get_array_value($options, "project_id");
        if ($project_filter > 0) {
            $where .= " AND t.project_id=$project_filter";
        }
        $client_id = (int) get_array_value($options, "client_id");
        if ($client_id > 0) {
            $where .= " AND p.client_id=$client_id";
        }
        $psql = "SELECT t.project_id, SUM(a.earned_points) AS pts
                 FROM $awards_table a
                 INNER JOIN $tasks_table t ON t.id=a.task_id
                 INNER JOIN $projects_table p ON p.id=t.project_id
                 WHERE $where
                 GROUP BY t.project_id";
        foreach ($db->query($psql)->getResult() as $pr) {
            $points_by_project[(int) $pr->project_id] = (float) $pr->pts;
        }

        $data = array();
        $total_tasks = 0;
        foreach ($rows as $row) {
            $seconds = (int) $row->total_seconds;
            if ($seconds < 0) {
                $seconds = 0;
            }
            $pid = (int) $row->project_id;
            $pts = isset($points_by_project[$pid]) ? $points_by_project[$pid] : 0.0;
            $tc = (int) $row->task_count;
            $total_tasks += $tc;
            $data[] = array(
                "project_id" => $pid,
                "project_title" => $this->_tg_trim($row->project_title),
                "client_name" => $row->client_name ? $this->_tg_trim($row->client_name) : "",
                "task_count" => $tc,
                "total_seconds" => $seconds,
                "total_time" => convert_seconds_to_time_format($seconds),
                "points_earned" => $pts,
                "points_earned_label" => function_exists("format_task_point_value") ? format_task_point_value($pts) : (string) $pts,
            );
        }

        echo json_encode(array(
            "success" => true,
            "data" => $data,
            "project_count" => count($data),
            "task_count" => $total_tasks,
        ));
    }

    /**
     * Phase 21 Level 2 — members for one project (batched). Kept for drift comparison.
     */
    function timesheet_grouped_members() {
        $this->access_only_team_members();
        $project_id = (int) $this->_tg_input("project_id");
        if (!$project_id || !$this->can_view_timesheet($project_id, true)) {
            echo json_encode(array("success" => false, "message" => app_lang("forbidden")));
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $options = $this->_timesheet_grouped_filter_options();
        $options["project_id"] = $project_id;
        $tasks = $this->Timesheets_model->get_grouped_tasks_for_project($options);

        $member_filter = (int) get_array_value($options, "member_id");
        $allowed = $this->_get_members_to_manage_timesheet();
        $allowed_map = null;
        if (is_array($allowed)) {
            $allowed_map = array_fill_keys(array_map("intval", $allowed), true);
        }

        $by_member = array(); // member_id => [task_ids]
        $has_unassigned = false;
        $task_ids = array();
        foreach ($tasks as $task) {
            $tid = (int) $task->id;
            $task_ids[$tid] = $tid;
            $participants = function_exists("get_task_participants") ? get_task_participants($task) : array();
            if (!$participants) {
                // Own/specific timesheet viewers do not get the Unassigned bucket
                if ($member_filter > 0 || $allowed_map !== null) {
                    continue;
                }
                $has_unassigned = true;
                if (!isset($by_member[0])) {
                    $by_member[0] = array();
                }
                $by_member[0][$tid] = $tid;
                continue;
            }
            foreach ($participants as $uid) {
                $uid = (int) $uid;
                if ($member_filter > 0 && $uid !== $member_filter) {
                    continue;
                }
                if ($allowed_map !== null && !isset($allowed_map[$uid])) {
                    continue;
                }
                if (!isset($by_member[$uid])) {
                    $by_member[$uid] = array();
                }
                $by_member[$uid][$tid] = $tid;
            }
        }

        $time_rows = $this->Timesheets_model->get_time_seconds_by_task_and_user(array_keys($task_ids));
        $time_map = array(); // user_id => task_id => seconds
        foreach ($time_rows as $tr) {
            $uid = (int) $tr->user_id;
            $tid = (int) $tr->task_id;
            if (!isset($time_map[$uid])) {
                $time_map[$uid] = array();
            }
            $time_map[$uid][$tid] = (int) $tr->total_seconds;
        }

        // Batch awards for earned points (not held)
        $awards_by_user = array();
        if ($task_ids) {
            $db = db_connect("default");
            $awards_table = $db->prefixTable("task_point_awards");
            $id_list = implode(",", $task_ids);
            $award_sql = "SELECT user_id, task_id, earned_points FROM $awards_table WHERE deleted=0 AND task_id IN ($id_list)";
            foreach ($db->query($award_sql)->getResult() as $ar) {
                $uid = (int) $ar->user_id;
                if (!isset($awards_by_user[$uid])) {
                    $awards_by_user[$uid] = array();
                }
                $awards_by_user[$uid][(int) $ar->task_id] = (float) $ar->earned_points;
            }
        }

        $user_ids = array_keys($by_member);
        $user_ids = array_filter($user_ids, function ($id) {
            return (int) $id > 0;
        });
        $users_map = array();
        if ($user_ids) {
            $db = db_connect("default");
            $users_table = $db->prefixTable("users");
            $u_list = implode(",", array_map("intval", $user_ids));
            $u_rows = $db->query("SELECT id, first_name, last_name, image FROM $users_table WHERE deleted=0 AND id IN ($u_list)")->getResult();
            foreach ($u_rows as $u) {
                $users_map[(int) $u->id] = $u;
            }
        }

        $data = array();
        foreach ($by_member as $uid => $m_task_ids) {
            $uid = (int) $uid;
            $seconds = 0;
            $points = 0.0;
            foreach ($m_task_ids as $tid) {
                if ($uid > 0) {
                    $seconds += isset($time_map[$uid][$tid]) ? (int) $time_map[$uid][$tid] : 0;
                    $points += isset($awards_by_user[$uid][$tid]) ? (float) $awards_by_user[$uid][$tid] : 0.0;
                } else {
                    // Unassigned: all time on those tasks
                    if (isset($time_map)) {
                        foreach ($time_map as $logger => $tasks_time) {
                            if (isset($tasks_time[$tid])) {
                                $seconds += (int) $tasks_time[$tid];
                            }
                        }
                    }
                }
            }
            if ($seconds < 0) {
                $seconds = 0;
            }
            $name = app_lang("unassigned") ?: "Unassigned";
            $avatar = "";
            if ($uid > 0) {
                $u = get_array_value($users_map, $uid);
                $name = $u ? $this->_tg_trim($u->first_name . " " . $u->last_name) : ("#" . $uid);
                $avatar = $u ? get_avatar($u->image) : get_avatar("");
            }
            $data[] = array(
                "user_id" => $uid,
                "name" => $name,
                "avatar" => $avatar,
                "task_count" => count($m_task_ids),
                "total_seconds" => $seconds,
                "total_time" => convert_seconds_to_time_format($seconds),
                "points_earned" => $points,
                "points_earned_label" => function_exists("format_task_point_value") ? format_task_point_value($points) : (string) $points,
            );
        }

        // Stable sort: named members A-Z, Unassigned last
        usort($data, function ($a, $b) {
            if ($a["user_id"] === 0) {
                return 1;
            }
            if ($b["user_id"] === 0) {
                return -1;
            }
            return strcasecmp($a["name"], $b["name"]);
        });

        // Only tasks visible under allowed members (no chip leak of others' tasks)
        $visible_task_ids = array();
        foreach ($by_member as $m_task_ids) {
            foreach ($m_task_ids as $tid) {
                $visible_task_ids[(int) $tid] = (int) $tid;
            }
        }
        $member_count = count($data);

        echo json_encode(array(
            "success" => true,
            "data" => $data,
            "member_count" => $member_count,
            "task_count" => count($visible_task_ids),
        ));
    }

    /**
     * Phase 21 Level 3 — one member's tasks in a project (batched).
     */
    function timesheet_grouped_member_tasks() {
        $this->access_only_team_members();
        $project_id = (int) $this->_tg_input("project_id");
        $user_id = (int) $this->_tg_input("user_id");
        if (!$project_id || !$this->can_view_timesheet($project_id, true)) {
            echo json_encode(array("success" => false, "message" => app_lang("forbidden")));
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $options = $this->_timesheet_grouped_filter_options();
        $options["project_id"] = $project_id;
        // Restrict to this member's participation (user_id 0 = unassigned only)
        if ($user_id > 0) {
            $options["member_id"] = $user_id;
        }
        $tasks = $this->Timesheets_model->get_grouped_tasks_for_project($options);

        $filtered = array();
        $task_ids = array();
        foreach ($tasks as $task) {
            $participants = function_exists("get_task_participants") ? get_task_participants($task) : array();
            if ($user_id > 0) {
                if (!in_array($user_id, array_map("intval", $participants), true)) {
                    continue;
                }
            } else {
                if ($participants) {
                    continue; // unassigned only
                }
            }
            $filtered[] = $task;
            $task_ids[(int) $task->id] = (int) $task->id;
        }

        // Enrich with Tasks_model (awards scoped to member) + collaborator_list in one batch
        $enriched = array();
        if ($task_ids) {
            $td_options = array(
                "task_ids" => implode(",", $task_ids),
            );
            if ($user_id > 0) {
                $td_options["specific_user_id"] = $user_id;
            }
            $only = $this->show_assigned_tasks_only_user_id();
            if ($only) {
                $td_options["show_assigned_tasks_only_user_id"] = $only;
            }
            $result = $this->Tasks_model->get_details($td_options);
            $rows = is_object($result) && method_exists($result, "getResult") ? $result->getResult() : array();
            foreach ($rows as $row) {
                $enriched[(int) $row->id] = $row;
            }
        }

        $time_rows = $this->Timesheets_model->get_time_seconds_by_task_and_user(array_keys($task_ids), $user_id > 0 ? $user_id : 0);
        $time_by_task = array();
        foreach ($time_rows as $tr) {
            $tid = (int) $tr->task_id;
            if ($user_id > 0) {
                $time_by_task[$tid] = (int) $tr->total_seconds;
            } else {
                $time_by_task[$tid] = (isset($time_by_task[$tid]) ? $time_by_task[$tid] : 0) + (int) $tr->total_seconds;
            }
        }

        $can_manage = false;
        if ($this->login_user->user_type === "staff" && ($this->login_user->is_admin || get_array_value($this->login_user->permissions, "timesheet_manage_permission"))) {
            $can_manage = true;
        }

        $data = array();
        foreach ($filtered as $task) {
            $tid = (int) $task->id;
            $full = get_array_value($enriched, $tid);
            if (!$full) {
                $full = $task;
            }

            // Phase 21D: Archived score = this member's rise_task_point_awards.earned_points only (no sync)
            $has_award = isset($full->awarded_points) && $full->awarded_points !== null && $full->awarded_points !== "";
            $award_obj = null;
            if ($has_award) {
                $award_obj = (object) array(
                    "earned_points" => $full->awarded_points,
                    "original_points" => isset($full->awarded_original_points) ? $full->awarded_original_points : (isset($full->points) ? $full->points : 0),
                    "reduction_percent" => isset($full->point_reduction_percent) ? $full->point_reduction_percent : 0,
                    "participants_count" => isset($full->awarded_participants_count) ? $full->awarded_participants_count : 1,
                    "is_collaborator" => !empty($full->awarded_is_collaborator) ? 1 : 0,
                );
            }
            $score_info = $this->_timesheet_grouped_score_text($full, $user_id, $award_obj);
            $archived = $score_info["archived"];
            // Use batched award fields already on $full — avoid per-task award reload N+1
            $score_html = "-";
            if ($user_id > 0 && $score_info["score"] !== "" && $score_info["score"] !== "-") {
                $score_html = "<span class='badge mt0 task-points-badge'>" . htmlspecialchars($score_info["score"]) . "</span>";
            }

            $start_date = "-";
            if (!empty($full->start_date) && is_date_exists($full->start_date)) {
                $start_date = format_to_date($full->start_date, false);
            }
            $deadline = "-";
            $deadline_overdue = false;
            if (!empty($full->deadline) && is_date_exists($full->deadline)) {
                $deadline = function_exists("format_task_deadline_with_end_time")
                    ? format_task_deadline_with_end_time($full->deadline, isset($full->end_time) ? $full->end_time : "")
                    : format_to_date($full->deadline, false);
                $status_id = isset($full->status_id) ? (string) $full->status_id : "";
                if (get_my_local_time("Y-m-d") > $full->deadline && $status_id != "3") {
                    $deadline_overdue = true;
                }
            }
            $created_at = "-";
            if (!empty($full->created_date) && is_date_exists($full->created_date)) {
                $created_at = format_to_date($full->created_date, false);
            }

            $collaborators_html = $this->_get_collaborators(isset($full->collaborator_list) ? $full->collaborator_list : "");
            if (!$collaborators_html) {
                $collaborators_html = "-";
            }

            $seconds = isset($time_by_task[$tid]) ? (int) $time_by_task[$tid] : 0;
            if ($seconds < 0) {
                $seconds = 0;
            }

            $data[] = array(
                "task_id" => $tid,
                "title" => $this->_tg_trim($full->title),
                "score_html" => $score_html,
                "start_date" => $start_date,
                "deadline" => $deadline,
                "deadline_overdue" => $deadline_overdue,
                "collaborators_html" => $collaborators_html,
                "created_at" => $created_at,
                "archived_score" => $archived,
                "total_seconds" => $seconds,
                "total_time" => convert_seconds_to_time_format($seconds),
                "entry_count" => 0, // filled below
            );
        }

        // Entry counts in one query
        if ($task_ids) {
            $db = db_connect("default");
            $pt = $db->prefixTable("project_time");
            $id_list = implode(",", $task_ids);
            $entry_where = $user_id > 0 ? " AND user_id=$user_id " : "";
            $ec_sql = "SELECT task_id, COUNT(*) AS cnt FROM $pt WHERE deleted=0 AND status != 'open' AND task_id IN ($id_list) $entry_where GROUP BY task_id";
            $counts = array();
            foreach ($db->query($ec_sql)->getResult() as $er) {
                $counts[(int) $er->task_id] = (int) $er->cnt;
            }
            foreach ($data as &$row) {
                $row["entry_count"] = isset($counts[$row["task_id"]]) ? $counts[$row["task_id"]] : 0;
            }
            unset($row);
        }

        echo json_encode(array("success" => true, "data" => $data, "can_manage" => $can_manage));
    }

    /**
     * Phase 21 Level 4 — time entries for member+task (batched, existing edit/delete).
     */
    function timesheet_grouped_time_entries() {
        $this->access_only_team_members();
        $project_id = (int) $this->_tg_input("project_id");
        $user_id = (int) $this->_tg_input("user_id");
        $task_id = (int) $this->_tg_input("task_id");
        if (!$project_id || !$task_id || !$this->can_view_timesheet($project_id, true)) {
            echo json_encode(array("success" => false, "message" => app_lang("forbidden")));
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $options = array(
            "project_id" => $project_id,
            "task_id" => $task_id,
            "status" => "none_open",
        );
        if ($user_id > 0) {
            $options["user_id"] = $user_id;
        }
        $members = $this->_get_members_to_manage_timesheet();
        if ($members != "all" && $this->login_user->user_type == "staff") {
            $options["allowed_members"] = $members;
        }

        $result = $this->Timesheets_model->get_details($options);
        $list = is_object($result) && method_exists($result, "getResult") ? $result->getResult() : array();

        $timesheet_manage_permission = get_array_value($this->login_user->permissions, "timesheet_manage_permission");
        $can_manage = $this->login_user->user_type === "staff" && ($this->login_user->is_admin || $timesheet_manage_permission);
        $only_hours = get_setting("users_can_input_only_total_hours_instead_of_period");

        $data = array();
        foreach ($list as $row) {
            $duration = convert_seconds_to_time_format($row->hours ? (round(($row->hours * 60), 0) * 60) : (abs(strtotime($row->end_time) - strtotime($row->start_time))));
            $options_html = "";
            if ($can_manage) {
                if ($row->user_id === $this->login_user->id && ($timesheet_manage_permission === "own_project_members_excluding_own" || $timesheet_manage_permission === "specific_excluding_own")) {
                    $options_html = "";
                } else {
                    $options_html = modal_anchor(get_uri("projects/timelog_modal_form"), "<i data-feather='edit' class='icon-16'></i>", array("class" => "edit", "title" => app_lang('edit_timelog'), "data-post-id" => $row->id))
                        . js_anchor("<i data-feather='x' class='icon-16'></i>", array('title' => app_lang('delete_timelog'), "class" => "delete", "data-id" => $row->id, "data-action-url" => get_uri("projects/delete_timelog"), "data-action" => "delete"));
                }
            }
            $data[] = array(
                "id" => (int) $row->id,
                "date" => $only_hours ? format_to_date($row->start_time) : format_to_datetime($row->start_time),
                "end_time" => $only_hours ? format_to_date($row->end_time) : format_to_datetime($row->end_time),
                "total" => $duration,
                "note" => $row->note ? $row->note : "",
                "options_html" => $options_html,
            );
        }

        echo json_encode(array("success" => true, "data" => $data));
    }

    /**
     * Phase 21C: human filter summary for Excel title / Print header.
     */
    private function _timesheet_grouped_filter_label($options) {
        $parts = array();
        $from = get_array_value($options, "created_from");
        $to = get_array_value($options, "created_to");
        $fmt_d = function ($d) {
            if (!$d) {
                return "…";
            }
            $ts = strtotime($d);
            return $ts ? date("d-m-Y", $ts) : $d;
        };
        if ($from || $to) {
            $parts[] = "Tasks created " . $fmt_d($from) . " to " . $fmt_d($to);
        }
        $member_id = (int) get_array_value($options, "member_id");
        if ($member_id > 0) {
            $u = $this->Users_model->get_one($member_id);
            $name = $u && $u->id ? $this->_tg_trim($u->first_name . " " . $u->last_name) : ("#" . $member_id);
            $parts[] = "Member: " . $name;
        }
        $project_id = (int) get_array_value($options, "project_id");
        if ($project_id > 0) {
            $p = $this->Projects_model->get_one($project_id);
            $parts[] = "Project: " . ($p && $p->title ? $this->_tg_trim($p->title) : ("#" . $project_id));
        }
        $client_id = (int) get_array_value($options, "client_id");
        if ($client_id > 0) {
            $c = $this->Clients_model->get_one($client_id);
            $parts[] = "Client: " . ($c && $c->company_name ? $this->_tg_trim($c->company_name) : ("#" . $client_id));
        }
        $search = trim((string) get_array_value($options, "search"));
        if ($search !== "") {
            $parts[] = "Search: " . $search;
        }
        return $parts ? implode(" | ", $parts) : "All tasks";
    }

    /**
     * Phase 21E: Score/Archived from the same helpers as Tasks page / Tasks Excel.
     * When awards exist, text describes what was actually awarded (no post-hoc split).
     */
    private function _timesheet_grouped_score_text($task, $uid, $award = null) {
        if ($uid <= 0) {
            return array("score" => "-", "archived" => "0");
        }

        $task_for_user = is_object($task) ? clone $task : $task;
        if ($award) {
            $task_for_user->awarded_points = $award->earned_points;
            $task_for_user->awarded_original_points = isset($award->original_points) ? $award->original_points : (isset($task->points) ? $task->points : 0);
            $task_for_user->point_reduction_percent = isset($award->reduction_percent) ? $award->reduction_percent : 0;
            $task_for_user->point_reduction_reason = isset($award->reduction_reason) ? $award->reduction_reason : "";
            $task_for_user->points_completed_date = isset($award->completed_date) ? $award->completed_date : "";
            $task_for_user->awarded_is_collaborator = !empty($award->is_collaborator) ? 1 : 0;
            $task_for_user->awarded_participants_count = !empty($award->participants_count) ? (int) $award->participants_count : 1;
        } else {
            // No award for this member: keep awarded_* unset so display does not invent a split from current collabs on Done tasks
            unset($task_for_user->awarded_points, $task_for_user->awarded_original_points, $task_for_user->awarded_participants_count, $task_for_user->awarded_is_collaborator);
        }

        // Mark pre-scoped so get_task_point_display skips award reload / sync_task_point_award N+1
        if ($uid > 0) {
            $task_for_user->_award_scoped_for = $uid;
        }
        $score = function_exists("get_task_points_score_plain_text")
            ? get_task_points_score_plain_text($task_for_user, array("for_user_id" => $uid, "compact" => true))
            : "-";
        $archived = function_exists("format_task_point_value")
            ? format_task_point_value($award ? $award->earned_points : 0)
            : ($award ? (string) $award->earned_points : "0");
        return array("score" => trim((string) $score), "archived" => $archived);
    }

    /**
     * Phase 21C: flat rows matching Grouped screen (task created filter).
     * One row per member×task×time-entry; zero-time tasks → one row with 00:00:00.
     * Batched: tasks, time entries, awards, users — no per-row queries.
     */
    private function _timesheet_grouped_build_flat_rows($options) {
        $member_filter = (int) get_array_value($options, "member_id");
        if ($member_filter < 0) {
            return array("rows" => array(), "total_seconds" => 0, "task_ids" => array(), "project_ids" => array());
        }

        $allowed = $this->_get_members_to_manage_timesheet();
        $allowed_map = null;
        if (is_array($allowed)) {
            $allowed_map = array_fill_keys(array_map("intval", $allowed), true);
            // Own/specific: never emit other members' rows (or unassigned)
            if ($member_filter <= 0 && count($allowed_map) === 1) {
                $member_filter = (int) array_key_first($allowed_map);
            } else if ($member_filter > 0 && !isset($allowed_map[$member_filter])) {
                return array("rows" => array(), "total_seconds" => 0, "task_ids" => array(), "project_ids" => array());
            }
        }

        // Same task set as Grouped Level 1/3 (Timesheets_model), not Tasks_model->get_details
        $task_options = array(
            "created_from" => get_array_value($options, "created_from"),
            "created_to" => get_array_value($options, "created_to"),
            "project_id" => get_array_value($options, "project_id"),
            "client_id" => get_array_value($options, "client_id"),
            "member_id" => $member_filter > 0 ? $member_filter : null,
            "search" => get_array_value($options, "search"),
        );
        $only = get_array_value($options, "show_assigned_tasks_only_user_id");
        if ($only) {
            $task_options["show_assigned_tasks_only_user_id"] = $only;
        }

        $tasks = $this->Timesheets_model->get_grouped_tasks_for_project($task_options);
        if (!$tasks) {
            return array("rows" => array(), "total_seconds" => 0, "task_ids" => array(), "project_ids" => array());
        }

        $task_ids = array();
        $project_ids = array();
        $tasks_by_id = array();
        foreach ($tasks as $task) {
            $tid = (int) $task->id;
            $task_ids[$tid] = $tid;
            $tasks_by_id[$tid] = $task;
            if (!empty($task->project_id)) {
                $project_ids[(int) $task->project_id] = (int) $task->project_id;
            }
        }

        $db = db_connect("default");
        $awards_by_task_user = array();
        $id_list = implode(",", $task_ids);
        $awards_table = $db->prefixTable("task_point_awards");
        foreach ($db->query("SELECT * FROM $awards_table WHERE deleted=0 AND task_id IN ($id_list)")->getResult() as $ar) {
            $awards_by_task_user[(int) $ar->task_id][(int) $ar->user_id] = $ar;
        }

        $entries = $this->Timesheets_model->get_time_entries_for_tasks(array_keys($task_ids), $member_filter > 0 ? $member_filter : 0);
        $entries_by_task_user = array();
        foreach ($entries as $en) {
            $tid = (int) $en->task_id;
            $uid = (int) $en->user_id;
            if ($allowed_map !== null && !isset($allowed_map[$uid])) {
                continue;
            }
            $entries_by_task_user[$tid][$uid][] = $en;
        }

        $member_ids = array();
        $task_member_map = array();
        foreach ($tasks_by_id as $tid => $task) {
            $participants = function_exists("get_task_participants") ? get_task_participants($task) : array();
            if (!$participants) {
                // Unassigned only when viewer can see all members (not own/specific)
                if ($member_filter > 0 || $allowed_map !== null) {
                    continue;
                }
                $task_member_map[$tid][0] = true;
                continue;
            }
            foreach ($participants as $uid) {
                $uid = (int) $uid;
                if ($member_filter > 0 && $uid !== $member_filter) {
                    continue;
                }
                if ($allowed_map !== null && !isset($allowed_map[$uid])) {
                    continue;
                }
                $task_member_map[$tid][$uid] = true;
                if ($uid > 0) {
                    $member_ids[$uid] = $uid;
                }
            }
            // Also resolve collaborator names
            if (!empty($task->collaborators)) {
                foreach (explode(",", $task->collaborators) as $cid) {
                    $cid = (int) $cid;
                    if ($cid > 0) {
                        $member_ids[$cid] = $cid;
                    }
                }
            }
            if (!empty($task->assigned_to)) {
                $member_ids[(int) $task->assigned_to] = (int) $task->assigned_to;
            }
        }

        $users_map = array();
        if ($member_ids) {
            $users_table = $db->prefixTable("users");
            $u_list = implode(",", $member_ids);
            foreach ($db->query("SELECT id, first_name, last_name, image, user_type FROM $users_table WHERE id IN ($u_list)")->getResult() as $u) {
                $users_map[(int) $u->id] = $u;
            }
        }

        $only_hours = get_setting("users_can_input_only_total_hours_instead_of_period");
        $flat = array();
        $total_seconds = 0;
        $exported_task_ids = array();
        $exported_project_ids = array();

        foreach ($tasks_by_id as $tid => $task) {
            if (empty($task_member_map[$tid])) {
                continue;
            }
            $exported_task_ids[$tid] = $tid;
            $exported_project_ids[(int) $task->project_id] = (int) $task->project_id;

            $project_title = $this->_tg_trim(isset($task->project_title) ? $task->project_title : "");
            $client_name = !empty($task->client_name) ? $this->_tg_trim($task->client_name) : "-";
            $task_title = $this->_tg_trim($task->title);

            $assigned_name = "-";
            if (!empty($task->assigned_to_user)) {
                $assigned_name = $this->_tg_trim($task->assigned_to_user);
            } else if (!empty($task->assigned_to) && isset($users_map[(int) $task->assigned_to])) {
                $au = $users_map[(int) $task->assigned_to];
                $assigned_name = $this->_tg_trim($au->first_name . " " . $au->last_name);
            }

            $collab_names = "-";
            if (!empty($task->collaborators)) {
                $names = array();
                foreach (explode(",", $task->collaborators) as $cid) {
                    $cid = (int) $cid;
                    if ($cid > 0 && isset($users_map[$cid])) {
                        $names[] = $this->_tg_trim($users_map[$cid]->first_name . " " . $users_map[$cid]->last_name);
                    }
                }
                if ($names) {
                    $collab_names = implode(", ", $names);
                }
            }

            $start_date = (!empty($task->start_date) && is_date_exists($task->start_date)) ? format_to_date($task->start_date, false) : "-";
            $deadline = "-";
            if (!empty($task->deadline) && is_date_exists($task->deadline)) {
                $deadline = format_to_date($task->deadline, false);
            }
            $created_at = (!empty($task->created_date) && is_date_exists($task->created_date)) ? format_to_date($task->created_date, false) : "-";
            $status = !empty($task->status_key_name) ? app_lang($task->status_key_name) : (isset($task->status_title) ? $task->status_title : "-");

            foreach ($task_member_map[$tid] as $uid => $_) {
                $uid = (int) $uid;
                $member_name = app_lang("unassigned") ?: "Unassigned";
                if ($uid > 0 && isset($users_map[$uid])) {
                    $member_name = $this->_tg_trim($users_map[$uid]->first_name . " " . $users_map[$uid]->last_name);
                }

                $award = ($uid > 0 && isset($awards_by_task_user[$tid][$uid])) ? $awards_by_task_user[$tid][$uid] : null;
                $score_info = $this->_timesheet_grouped_score_text($task, $uid, $award);
                $score = $score_info["score"];
                $archived = $score_info["archived"];

                $member_entries = ($uid > 0 && isset($entries_by_task_user[$tid][$uid])) ? $entries_by_task_user[$tid][$uid] : array();
                if ($uid === 0 && isset($entries_by_task_user[$tid])) {
                    $member_entries = array();
                    foreach ($entries_by_task_user[$tid] as $list) {
                        foreach ($list as $en) {
                            $member_entries[] = $en;
                        }
                    }
                }

                if (!$member_entries) {
                    $flat[] = array(
                        "member" => $member_name,
                        "member_id" => $uid,
                        "project" => $project_title,
                        "project_id" => (int) $task->project_id,
                        "client" => $client_name,
                        "task" => $task_title,
                        "task_id" => $tid,
                        "date" => "",
                        "end_time" => "",
                        "total" => "00:00:00",
                        "total_seconds" => 0,
                        "hours" => "0",
                        "note" => "",
                        "id" => $tid,
                        "score" => $score,
                        "start_date" => $start_date,
                        "deadline" => $deadline,
                        "assigned_to" => $assigned_name,
                        "collaborators" => $collab_names,
                        "status" => $status,
                        "created_at" => $created_at,
                        "archived_score" => $archived,
                        "sort_date" => "",
                    );
                    continue;
                }

                foreach ($member_entries as $en) {
                    $secs = isset($en->duration_seconds) ? (int) $en->duration_seconds : 0;
                    if ($secs < 0) {
                        $secs = 0;
                    }
                    $total_seconds += $secs;
                    $duration = convert_seconds_to_time_format($secs);
                    $date_cell = $only_hours ? format_to_date($en->start_time) : format_to_datetime($en->start_time);
                    $end_cell = $only_hours ? format_to_date($en->end_time) : format_to_datetime($en->end_time);
                    $flat[] = array(
                        "member" => $member_name,
                        "member_id" => $uid,
                        "project" => $project_title,
                        "project_id" => (int) $task->project_id,
                        "client" => $client_name,
                        "task" => $task_title,
                        "task_id" => $tid,
                        "date" => $date_cell,
                        "end_time" => $end_cell,
                        "total" => $duration,
                        "total_seconds" => $secs,
                        "hours" => to_decimal_format(convert_time_string_to_decimal($duration)),
                        "note" => $en->note ? $en->note : "",
                        "id" => $tid,
                        "score" => $score,
                        "start_date" => $start_date,
                        "deadline" => $deadline,
                        "assigned_to" => $assigned_name,
                        "collaborators" => $collab_names,
                        "status" => $status,
                        "created_at" => $created_at,
                        "archived_score" => $archived,
                        "sort_date" => $en->start_time,
                    );
                }
            }
        }

        usort($flat, function ($a, $b) {
            $c = strcasecmp($a["project"], $b["project"]);
            if ($c) {
                return $c;
            }
            $c = strcasecmp($a["member"], $b["member"]);
            if ($c) {
                return $c;
            }
            $c = strcasecmp($a["task"], $b["task"]);
            if ($c) {
                return $c;
            }
            return strcmp((string) $a["sort_date"], (string) $b["sort_date"]);
        });

        return array(
            "rows" => $flat,
            "total_seconds" => $total_seconds,
            "task_ids" => array_values($exported_task_ids),
            "project_ids" => array_values($exported_project_ids),
        );
    }

    private function _timesheet_grouped_flat_to_datatable_row($r) {
        return array(
            $r["member"],
            $r["project"],
            $r["client"],
            $r["task"],
            $r["sort_date"] ?: "",
            $r["date"] !== "" ? $r["date"] : "-",
            $r["sort_date"] ?: "",
            $r["end_time"] !== "" ? $r["end_time"] : "-",
            $r["total"],
            $r["hours"],
            $r["note"],
            $r["id"],
            $r["score"],
            $r["start_date"],
            $r["deadline"],
            $r["assigned_to"],
            $r["collaborators"],
            $r["status"],
            $r["created_at"],
            $r["archived_score"],
            "", // options
        );
    }

    /**
     * Phase 21C: DataTable source — same flat rows as Excel/Print (toolbar = task created filters).
     */
    function timesheet_grouped_flat_list_data() {
        $this->access_only_team_members();
        if (!$this->can_view_timesheet(0, true)) {
            echo json_encode(array("data" => array()));
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $options = $this->_timesheet_grouped_filter_options();
        $built = $this->_timesheet_grouped_build_flat_rows($options);
        $data = array();
        foreach ($built["rows"] as $r) {
            $data[] = $this->_timesheet_grouped_flat_to_datatable_row($r);
        }
        echo json_encode(array(
            "data" => $data,
            "recordsTotal" => count($data),
            "recordsFiltered" => count($data),
            "filter_label" => $this->_timesheet_grouped_filter_label($options),
            "total_seconds" => $built["total_seconds"],
            "total_time" => convert_seconds_to_time_format($built["total_seconds"]),
            "task_count" => count($built["task_ids"]),
            "project_count" => count($built["project_ids"]),
        ));
    }

    /**
     * Phase 21C: Excel (.xlsx) or Print HTML from current toolbar filters.
     */
    function timesheet_grouped_export() {
        $this->access_only_team_members();
        if (!$this->can_view_timesheet(0, true)) {
            app_redirect("forbidden");
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $format = strtolower((string) ($this->_tg_input("format") ?: "xlsx"));
        $options = $this->_timesheet_grouped_filter_options();
        $built = $this->_timesheet_grouped_build_flat_rows($options);
        $label = $this->_timesheet_grouped_filter_label($options);
        $headers = array(
            app_lang("member"),
            app_lang("project"),
            app_lang("client"),
            app_lang("task"),
            app_lang("date"),
            app_lang("end_time"),
            app_lang("total"),
            app_lang("hours"),
            app_lang("note"),
            app_lang("id"),
            app_lang("selected_month_task_points"),
            app_lang("start_date"),
            app_lang("deadline"),
            app_lang("assigned_to"),
            app_lang("collaborators"),
            app_lang("status"),
            app_lang("created_at"),
            app_lang("gained_points"),
        );

        if ($format === "print") {
            $html = "<!DOCTYPE html><html><head><meta charset='utf-8'><title>" . htmlspecialchars($label) . "</title>";
            $html .= "<style>body{font-family:sans-serif;font-size:12px} table{border-collapse:collapse;width:100%} th,td{border:1px solid #ccc;padding:4px 6px;text-align:left} th{background:#f5f5f5} .num{text-align:right;font-variant-numeric:tabular-nums} h1{font-size:14px}</style></head><body>";
            $html .= "<h1>" . htmlspecialchars($label) . "</h1><table><thead><tr>";
            foreach ($headers as $h) {
                $html .= "<th>" . htmlspecialchars($h) . "</th>";
            }
            $html .= "</tr></thead><tbody>";
            foreach ($built["rows"] as $r) {
                $html .= "<tr>";
                $cells = array($r["member"], $r["project"], $r["client"], $r["task"], $r["date"], $r["end_time"], $r["total"], $r["hours"], $r["note"], $r["id"], $r["score"], $r["start_date"], $r["deadline"], $r["assigned_to"], $r["collaborators"], $r["status"], $r["created_at"], $r["archived_score"]);
                foreach ($cells as $i => $c) {
                    $cls = ($i === 6 || $i === 7) ? " class='num'" : "";
                    $html .= "<td$cls>" . htmlspecialchars((string) $c) . "</td>";
                }
                $html .= "</tr>";
            }
            $total_label = convert_seconds_to_time_format($built["total_seconds"]);
            $html .= "</tbody><tfoot><tr><th colspan='6'>Total</th><th class='num'>" . htmlspecialchars($total_label) . "</th><th colspan='11'></th></tr></tfoot></table>";
            $html .= "<script>window.onload=function(){window.print();}</script></body></html>";
            echo $html;
            return;
        }

        // xlsx via PhpSpreadsheet
        require_once(APPPATH . "ThirdParty/PHPOffice-PhpSpreadsheet/vendor/autoload.php");
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle("Timesheets");
        $sheet->setCellValue("A1", $label);
        $sheet->mergeCells("A1:R1");
        $col = 1;
        foreach ($headers as $h) {
            $sheet->setCellValueByColumnAndRow($col, 2, $h);
            $col++;
        }
        $rowNum = 3;
        foreach ($built["rows"] as $r) {
            $cells = array($r["member"], $r["project"], $r["client"], $r["task"], $r["date"], $r["end_time"], $r["total"], $r["hours"], $r["note"], $r["id"], $r["score"], $r["start_date"], $r["deadline"], $r["assigned_to"], $r["collaborators"], $r["status"], $r["created_at"], $r["archived_score"]);
            $col = 1;
            foreach ($cells as $c) {
                $sheet->setCellValueByColumnAndRow($col, $rowNum, $c);
                $col++;
            }
            $rowNum++;
        }
        // Single Total row — sum of exported duration only (never Score/Archived)
        $sheet->setCellValueByColumnAndRow(1, $rowNum, "Total");
        $sheet->setCellValueByColumnAndRow(7, $rowNum, convert_seconds_to_time_format($built["total_seconds"]));

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $filename = "timesheets_" . date("Ymd_His") . ".xlsx";
        header("Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet");
        header("Content-Disposition: attachment; filename=\"" . $filename . "\"");
        header("Cache-Control: max-age=0");
        $writer->save("php://output");
        exit();
    }

    /* load all timesheets summary view */

    function all_timesheet_summary() {
        $this->access_only_team_members();

        $members = $this->_get_members_to_manage_timesheet();

        $view_data['group_by_dropdown'] = json_encode(
                array(
                    array("id" => "", "text" => "- " . app_lang("group_by") . " -"),
                    array("id" => "member", "text" => app_lang("member")),
                    array("id" => "project", "text" => app_lang("project")),
                    array("id" => "task", "text" => app_lang("task"))
        ));

        $view_data['members_dropdown'] = json_encode($this->_prepare_members_dropdown_for_timesheet_filter($members));
        $view_data['projects_dropdown'] = json_encode($this->_get_all_projects_dropdown_list_for_timesheets_filter());
        $view_data['clients_dropdown'] = json_encode($this->_get_clients_dropdown());
        $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("timesheets", $this->login_user->is_admin, $this->login_user->user_type);

        return $this->template->view("projects/timesheets/all_summary_list", $view_data);
    }

    /* load milestones view */

    function milestones($project_id) {
        validate_numeric_value($project_id);
        $this->init_project_permission_checker($project_id);

        if (!$this->can_view_milestones()) {
            app_redirect("forbidden");
        }

        $view_data['project_id'] = $project_id;

        $view_data["can_create_milestones"] = $this->can_create_milestones();
        $view_data["can_edit_milestones"] = $this->can_edit_milestones();
        $view_data["can_delete_milestones"] = $this->can_delete_milestones();

        return $this->template->view("projects/milestones/index", $view_data);
    }

    /* load milestone add/edit modal */

    function milestone_modal_form() {
        $id = $this->request->getPost('id');
        $view_data['model_info'] = $this->Milestones_model->get_one($this->request->getPost('id'));
        $project_id = $this->request->getPost('project_id') ? $this->request->getPost('project_id') : $view_data['model_info']->project_id;

        $this->init_project_permission_checker($project_id);

        if ($id) {
            if (!$this->can_edit_milestones()) {
                app_redirect("forbidden");
            }
        } else {
            if (!$this->can_create_milestones()) {
                app_redirect("forbidden");
            }
        }

        $view_data['project_id'] = $project_id;

        return $this->template->view('projects/milestones/modal_form', $view_data);
    }

    /* insert/update a milestone */

    function save_milestone() {

        $id = $this->request->getPost('id');
        $project_id = $this->request->getPost('project_id');

        $this->init_project_permission_checker($project_id);

        if ($id) {
            if (!$this->can_edit_milestones()) {
                app_redirect("forbidden");
            }
        } else {
            if (!$this->can_create_milestones()) {
                app_redirect("forbidden");
            }
        }

        $data = array(
            "title" => $this->request->getPost('title'),
            "description" => $this->request->getPost('description'),
            "project_id" => $this->request->getPost('project_id'),
            "due_date" => $this->request->getPost('due_date')
        );
        $save_id = $this->Milestones_model->ci_save($data, $id);
        if ($save_id) {
            echo json_encode(array("success" => true, "data" => $this->_milestone_row_data($save_id), 'id' => $save_id, 'message' => app_lang('record_saved')));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
        }
    }

    /* delete/undo a milestone */

    function delete_milestone() {

        $id = $this->request->getPost('id');
        $info = $this->Milestones_model->get_one($id);
        $this->init_project_permission_checker($info->project_id);

        if (!$this->can_delete_milestones()) {
            app_redirect("forbidden");
        }

        if ($this->request->getPost('undo')) {
            if ($this->Milestones_model->delete($id, true)) {
                echo json_encode(array("success" => true, "data" => $this->_milestone_row_data($id), "message" => app_lang('record_undone')));
            } else {
                echo json_encode(array("success" => false, app_lang('error_occurred')));
            }
        } else {
            if ($this->Milestones_model->delete($id)) {
                echo json_encode(array("success" => true, 'message' => app_lang('record_deleted')));
            } else {
                echo json_encode(array("success" => false, 'message' => app_lang('record_cannot_be_deleted')));
            }
        }
    }

    /* list of milestones, prepared for datatable  */

    function milestones_list_data($project_id = 0) {
        validate_numeric_value($project_id);
        $this->init_project_permission_checker($project_id);

        $options = array("project_id" => $project_id);
        $list_data = $this->Milestones_model->get_details($options)->getResult();
        $result = array();
        foreach ($list_data as $data) {
            $result[] = $this->_make_milestone_row($data);
        }
        echo json_encode(array("data" => $result));
    }

    /* return a row of milestone list  table */

    private function _milestone_row_data($id) {
        $options = array("id" => $id);
        $data = $this->Milestones_model->get_details($options)->getRow();
        $this->init_project_permission_checker($data->project_id);

        return $this->_make_milestone_row($data);
    }

    /* prepare a row of milestone list table */

    private function _make_milestone_row($data) {

        //calculate milestone progress
        $progress = $data->total_points ? round(($data->completed_points / $data->total_points) * 100) : 0;
        $class = "bg-primary";
        if ($progress == 100) {
            $class = "progress-bar-success";
        }

        $total_tasks = $data->total_tasks ? $data->total_tasks : 0;
        $completed_tasks = $data->completed_tasks ? $data->completed_tasks : 0;

        $progress_bar = "<div class='ml10 mr10 clearfix'><span class='float-start'>$completed_tasks/$total_tasks</span><span class='float-end'>$progress%</span></div><div class='progress mt0' title='$progress%'>
            <div  class='progress-bar $class' role='progressbar' aria-valuenow='$progress' aria-valuemin='0' aria-valuemax='100' style='width: $progress%'>
            </div>
        </div>";

        //define milesone color based on due date
        $due_date = date("L", strtotime($data->due_date));
        $label_class = "";
        if ($progress == 100) {
            $label_class = "bg-success";
        } else if ($progress !== 100 && get_my_local_time("Y-m-d") > $data->due_date) {
            $label_class = "bg-danger";
        } else if ($progress !== 100 && get_my_local_time("Y-m-d") == $data->due_date) {
            $label_class = "bg-warning";
        } else {
            $label_class = "bg-primary";
        }

        $day_or_year_name = "";
        if (date("Y", strtotime(get_current_utc_time())) === date("Y", strtotime($data->due_date))) {
            $day_or_year_name = app_lang(strtolower(date("l", strtotime($data->due_date)))); //get day name from language
        } else {
            $day_or_year_name = date("Y", strtotime($data->due_date)); //get current year
        }

        $month_name = app_lang(strtolower(date("F", strtotime($data->due_date)))); //get month name from language

        $due_date = "<div class='milestone float-start' title='" . format_to_date($data->due_date) . "'>
            <span class='badge $label_class'>" . $month_name . "</span>
            <h1>" . date("d", strtotime($data->due_date)) . "</h1>
            <span>" . $day_or_year_name . "</span>
            </div>
            "
        ;

        $optoins = "";
        if ($this->can_edit_milestones()) {
            $optoins .= modal_anchor(get_uri("projects/milestone_modal_form"), "<i data-feather='edit' class='icon-16'></i>", array("class" => "edit", "title" => app_lang('edit_milestone'), "data-post-id" => $data->id));
        }

        if ($this->can_delete_milestones()) {
            $optoins .= js_anchor("<i data-feather='x' class='icon-16'></i>", array('title' => app_lang('delete_milestone'), "class" => "delete", "data-id" => $data->id, "data-action-url" => get_uri("projects/delete_milestone"), "data-action" => "delete"));
        }


        $title = "<div><b>" . $data->title . "</b></div>";
        if ($data->description) {
            $title .= "<div>" . nl2br($data->description) . "<div>";
        }

        return array(
            $data->due_date,
            $due_date,
            $title,
            $progress_bar,
            $optoins
        );
    }

    /* load task list view tab */

    function tasks($project_id) {
        validate_numeric_value($project_id);

        $this->init_project_permission_checker($project_id);

        if (!$this->can_view_tasks($project_id)) {
            app_redirect("forbidden");
        }

        $view_data['project_id'] = $project_id;
        $view_data['view_type'] = "project_tasks";

        $view_data['can_create_tasks'] = $this->can_create_tasks();
        $view_data['can_edit_tasks'] = $this->can_edit_tasks();
        $view_data['can_delete_tasks'] = $this->can_delete_tasks();
        $view_data["show_milestone_info"] = $this->can_view_milestones();

        $view_data['milestone_dropdown'] = $this->_get_milestones_dropdown_list($project_id);
        $view_data['priorities_dropdown'] = $this->_get_priorities_dropdown_list();
        $view_data['assigned_to_dropdown'] = $this->_get_project_members_dropdown_list($project_id);
        $view_data["custom_field_headers"] = $this->Custom_fields_model->get_custom_field_headers_for_table("tasks", $this->login_user->is_admin, $this->login_user->user_type);
        $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("tasks", $this->login_user->is_admin, $this->login_user->user_type);

        $exclude_status_ids = $this->get_removed_task_status_ids($project_id);
        $view_data['task_statuses'] = $this->Task_status_model->get_details(array("exclude_status_ids" => $exclude_status_ids))->getResult();

        $view_data["show_assigned_tasks_only"] = get_array_value($this->login_user->permissions, "show_assigned_tasks_only");

        return $this->template->view("projects/tasks/index", $view_data);
    }

    private function get_removed_task_status_ids($project_id = 0) {
        if (!$project_id) {
            return "";
        }

        $this->init_project_settings($project_id);
        return get_setting("remove_task_statuses");
    }

    /* load task kanban view of view tab */

    function tasks_kanban($project_id) {
        validate_numeric_value($project_id);
        $this->init_project_permission_checker($project_id);

        if (!$this->can_view_tasks($project_id)) {
            app_redirect("forbidden");
        }

        $view_data['project_id'] = $project_id;

        $view_data['can_create_tasks'] = $this->can_create_tasks();
        $view_data["show_milestone_info"] = $this->can_view_milestones();

        $view_data['milestone_dropdown'] = $this->_get_milestones_dropdown_list($project_id);
        $view_data['priorities_dropdown'] = $this->_get_priorities_dropdown_list();
        $view_data['assigned_to_dropdown'] = $this->_get_project_members_dropdown_list($project_id);

        $exclude_status_ids = $this->get_removed_task_status_ids($project_id);
        $view_data['task_statuses'] = $this->Task_status_model->get_details(array("exclude_status_ids" => $exclude_status_ids))->getResult();
        $view_data['can_edit_tasks'] = $this->can_edit_tasks();
        $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("tasks", $this->login_user->is_admin, $this->login_user->user_type);

        return $this->template->view("projects/tasks/kanban/project_tasks", $view_data);
    }

    /* get list of milestones for filter */

    function get_milestones_for_filter() {

        $this->access_only_team_members();
        $project_id = $this->request->getPost("project_id");
        if ($project_id) {
            echo $this->_get_milestones_dropdown_list($project_id);
        }
    }

    private function _get_milestones_dropdown_list($project_id = 0) {
        $milestones = $this->Milestones_model->get_details(array("project_id" => $project_id, "deleted" => 0))->getResult();
        $milestone_dropdown = array(array("id" => "", "text" => "- " . app_lang("milestone") . " -"));

        foreach ($milestones as $milestone) {
            $milestone_dropdown[] = array("id" => $milestone->id, "text" => $milestone->title);
        }
        return json_encode($milestone_dropdown);
    }

    private function _get_priorities_dropdown_list($priority_id = 0) {
        $priorities = $this->Task_priority_model->get_details()->getResult();
        $priorities_dropdown = array(array("id" => "", "text" => "- " . app_lang("priority") . " -"));

        //if there is any specific priority selected, select only the priority.
        $selected_status = false;
        foreach ($priorities as $priority) {
            if (isset($priority_id) && $priority_id) {
                if ($priority->id == $priority_id) {
                    $selected_status = true;
                } else {
                    $selected_status = false;
                }
            }

            $priorities_dropdown[] = array("id" => $priority->id, "text" => $priority->title, "isSelected" => $selected_status);
        }
        return json_encode($priorities_dropdown);
    }

    private function _get_project_members_dropdown_list($project_id = 0) {
        if ($this->login_user->user_type === "staff") {
            $assigned_to_dropdown = array(array("id" => "", "text" => "- " . app_lang("assigned_to") . " -"));
            $assigned_to_list = $this->Project_members_model->get_project_members_dropdown_list($project_id, array(), true, true)->getResult();
            foreach ($assigned_to_list as $assigned_to) {
                $assigned_to_dropdown[] = array("id" => $assigned_to->user_id, "text" => $assigned_to->member_name);
            }
        } else {
            $assigned_to_dropdown = array(
                array("id" => "", "text" => app_lang("all_tasks")),
                array("id" => $this->login_user->id, "text" => app_lang("my_tasks"))
            );
        }

        return json_encode($assigned_to_dropdown);
    }

    function all_tasks($tab = "", $status_id = 0, $priority_id = 0, $type = "") {
        $this->access_only_team_members();
        $view_data['project_id'] = 0;
        $projects = $this->Tasks_model->get_my_projects_dropdown_list($this->login_user->id)->getResult();
        $projects_dropdown = array(array("id" => "", "text" => "- " . app_lang("project") . " -"));
        foreach ($projects as $project) {
            if ($project->project_id && $project->project_title) {
                $projects_dropdown[] = array("id" => $project->project_id, "text" => $project->project_title);
            }
        }

        $team_members_dropdown = array(array("id" => "", "text" => "- " . app_lang("team_member") . " -"));
        $assigned_to_list = $this->Users_model->get_dropdown_list(array("first_name", "last_name"), "id", array("deleted" => 0, "user_type" => "staff"));
        $filter_user_id = $this->request->getGet('specific_user_id') ?: $this->request->getGet('assigned_to');
        foreach ($assigned_to_list as $key => $value) {

            if ($filter_user_id) {
                if ($key == $filter_user_id) {
                    $team_members_dropdown[] = array("id" => $key, "text" => $value, "isSelected" => true);
                } else {
                    $team_members_dropdown[] = array("id" => $key, "text" => $value);
                }
            } else if (($status_id || $priority_id) && $type != "my_tasks_overview") {
                $team_members_dropdown[] = array("id" => $key, "text" => $value);
            } else {
                if ($key == $this->login_user->id) {
                    $team_members_dropdown[] = array("id" => $key, "text" => $value, "isSelected" => true);
                } else {
                    $team_members_dropdown[] = array("id" => $key, "text" => $value);
                }
            }
        }

        if (!$status_id && $this->request->getGet('status_id')) {
            $status_id = (int) $this->request->getGet('status_id');
        }
        $selected_deadline = $this->request->getGet('deadline');

        $view_data['tab'] = $tab;
        $view_data['selected_status_id'] = $status_id;
        $view_data['selected_deadline'] = $selected_deadline;

        $created_by_dropdown = array(array("id" => "", "text" => "- " . app_lang("created_by") . " -"));
        foreach ($assigned_to_list as $key => $value) {
            $created_by_dropdown[] = array("id" => $key, "text" => $value);
        }
        $view_data['created_by_dropdown'] = json_encode($created_by_dropdown);

        $view_data['team_members_dropdown'] = json_encode($team_members_dropdown);
        $view_data["custom_field_headers"] = $this->Custom_fields_model->get_custom_field_headers_for_table("tasks", $this->login_user->is_admin, $this->login_user->user_type);
        $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("tasks", $this->login_user->is_admin, $this->login_user->user_type);

        $view_data['task_statuses'] = $this->Task_status_model->get_details()->getResult();

        $view_data['projects_dropdown'] = json_encode($projects_dropdown);
        $view_data['can_create_tasks'] = $this->can_create_tasks(false);
        $view_data['show_task_options'] = $this->can_create_tasks(false)
                || $this->can_manage_all_projects()
                || get_array_value($this->login_user->permissions, "can_edit_tasks") == "1";
        $view_data['priorities_dropdown'] = $this->_get_priorities_dropdown_list($priority_id);

        return $this->template->rander("projects/tasks/my_tasks", $view_data);
    }

    function all_tasks_kanban() {

        $projects = $this->Tasks_model->get_my_projects_dropdown_list($this->login_user->id)->getResult();
        $projects_dropdown = array(array("id" => "", "text" => "- " . app_lang("project") . " -"));
        foreach ($projects as $project) {
            if ($project->project_id && $project->project_title) {
                $projects_dropdown[] = array("id" => $project->project_id, "text" => $project->project_title);
            }
        }

        $team_members_dropdown = array(array("id" => "", "text" => "- " . app_lang("team_member") . " -"));
        $assigned_to_list = $this->Users_model->get_dropdown_list(array("first_name", "last_name"), "id", array("deleted" => 0, "user_type" => "staff"));
        foreach ($assigned_to_list as $key => $value) {

            if ($key == $this->login_user->id) {
                $team_members_dropdown[] = array("id" => $key, "text" => $value, "isSelected" => true);
            } else {
                $team_members_dropdown[] = array("id" => $key, "text" => $value);
            }
        }

        $view_data['team_members_dropdown'] = json_encode($team_members_dropdown);
        $created_by_dropdown = array(array("id" => "", "text" => "- " . app_lang("created_by") . " -"));
        foreach ($assigned_to_list as $key => $value) {
            $created_by_dropdown[] = array("id" => $key, "text" => $value);
        }
        $view_data['created_by_dropdown'] = json_encode($created_by_dropdown);
        $view_data['priorities_dropdown'] = $this->_get_priorities_dropdown_list();

        $view_data['projects_dropdown'] = json_encode($projects_dropdown);
        $view_data['can_create_tasks'] = $this->can_create_tasks(false);

        $view_data['task_statuses'] = $this->Task_status_model->get_details()->getResult();
        $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("tasks", $this->login_user->is_admin, $this->login_user->user_type);

        return $this->template->rander("projects/tasks/kanban/all_tasks", $view_data);
    }

    function monthly_task_points() {
        $this->access_only_team_members();

        $user_id = $this->request->getGet("user_id");
        if (!$user_id) {
            $user_id = $this->request->getPost("user_id");
        }
        if (!$user_id) {
            $user_id = $this->login_user->id;
        }
        validate_numeric_value($user_id);

        $month_param = $this->request->getGet("month");
        if (!$month_param) {
            $month_param = $this->request->getPost("month");
        }
        $parsed = parse_task_points_month($month_param);
        $summary = get_user_task_points_header_summary($user_id, array("month" => $parsed["value"]));
        $label_date = strtotime($parsed["value"] . "-01");

        echo json_encode(array(
            "success" => true,
            "user_id" => (int) $user_id,
            "month" => $parsed["value"],
            "points" => $summary["score_label"],
            "points_raw" => (float) $summary["score"],
            "total_earned_score_label" => $summary["score_label"],
            "total_earned_score" => (float) $summary["score"],
            "solo_earned_points_label" => $summary["solo_earned_label"],
            "solo_earned_points" => (float) $summary["solo_earned"],
            "solo_overall_points_label" => $summary["solo_overall_label"],
            "solo_overall_points" => (float) $summary["solo_overall"],
            "collab_earned_points_label" => $summary["collab_earned_label"],
            "collab_earned_points" => (float) $summary["collab_earned"],
            "collab_overall_points_label" => $summary["collab_overall_label"],
            "collab_overall_points" => (float) $summary["collab_overall"],
            "held_points_label" => isset($summary["held_points_label"]) ? $summary["held_points_label"] : "0",
            "held_points" => isset($summary["held_points"]) ? (float) $summary["held_points"] : 0,
            "label" => $label_date ? date("F Y", $label_date) : $parsed["value"]
        ));
    }

    //check user's task editting permission on changing of project
    function can_edit_task_of_the_project($project_id = 0) {
        validate_numeric_value($project_id);
        if ($project_id) {
            $this->init_project_permission_checker($project_id);

            if ($this->can_edit_tasks()) {
                echo json_encode(array("success" => true));
            } else {
                echo json_encode(array("success" => false));
            }
        }
    }

    function all_tasks_kanban_data() {

        $this->access_only_team_members();

        $project_id = $this->request->getPost('project_id');

        $this->init_project_permission_checker($project_id);

        $specific_user_id = $this->request->getPost('specific_user_id');

        $options = array(
            "specific_user_id" => $specific_user_id,
            "created_by" => $this->request->getPost('created_by'),
            "project_id" => $project_id,
            "milestone_id" => $this->request->getPost('milestone_id'),
            "priority_id" => $this->request->getPost('priority_id'),
            "deadline" => $this->request->getPost('deadline'),
            "deadline_from" => $this->request->getPost('deadline_from'),
            "deadline_to" => $this->request->getPost('deadline_to'),
            "created_from" => $this->request->getPost('created_from'),
            "created_to" => $this->request->getPost('created_to'),
            "search" => $this->request->getPost('search'),
            "project_status" => "open",
            "unread_status_user_id" => $this->login_user->id,
            "show_assigned_tasks_only_user_id" => $this->show_assigned_tasks_only_user_id(),
            "quick_filter" => $this->request->getPost("quick_filter"),
            "custom_field_filter" => $this->prepare_custom_field_filter_values("tasks", $this->login_user->is_admin, $this->login_user->user_type)
        );

        $view_data['can_edit_tasks'] = $this->can_edit_tasks();
        $view_data['project_id'] = $project_id;

        if (!$this->can_manage_all_projects()) {
            $options["project_member_id"] = $this->login_user->id; //don't show all tasks to non-admin users
        }

        // Phase 23b: do NOT apply exclude_review_tasks_for_assignee on Kanban.
        // Stamped In review tasks stay hidden on the Tasks list (intentional) but remain
        // visible here and in global task search so assignees can still find them.

        $max_sort = $this->request->getPost('max_sort');
        $column_id = $this->request->getPost('kanban_column_id');

        if ($column_id) {
            //load only signle column data. load more.. 
            $options["get_after_max_sort"] = $max_sort;
            $options["status_id"] = $column_id;
            $options["limit"] = 100;
            $view_data["tasks"] = $this->Tasks_model->get_kanban_details($options)->getResult();
            $this->_load_open_timers_for_task_list($view_data["tasks"]);
            $view_data["open_timers_by_task"] = $this->open_timers_by_task;

            return $this->template->view('projects/tasks/kanban/kanban_column_items', $view_data);
        } else {
            $task_count_query_options = $options;
            $task_count_query_options["return_task_counts_only"] = true;
            $task_counts = $this->Tasks_model->get_kanban_details($task_count_query_options)->getResult();
            $column_tasks_count = array();
            foreach ($task_counts as $task_count) {
                $column_tasks_count[$task_count->status_id] = $task_count->tasks_count;
            }

            // All tasks kanban: exclude Changes when workflow is disabled; keep In review and Changes when enabled
            $exclude_status_ids = $this->get_removed_task_status_ids($project_id);
            if (!get_setting("task_review_workflow_enabled")) {
                $changes_id = function_exists('get_changes_task_status_id') ? (int) get_changes_task_status_id() : 0;
                if ($changes_id) {
                    $exclude_status_ids = $exclude_status_ids ? ($exclude_status_ids . "," . $changes_id) : (string) $changes_id;
                }
            }
            $statuses = $this->Task_status_model->get_details(array("hide_from_kanban" => 0, "exclude_status_ids" => $exclude_status_ids));

            $view_data["total_columns"] = $statuses->resultID->num_rows;
            $columns = $statuses->getResult();

            $tasks_list = array();

            foreach ($columns as $column) {
                $status_id = $column->id;

                //find the tasks if there is any task
                if (get_array_value($column_tasks_count, $status_id)) {
                    $options["status_id"] = $status_id;
                    $options["limit"] = 15;

                    $tasks_list[$status_id] = $this->Tasks_model->get_kanban_details($options)->getResult();
                }
            }

            $flat = array();
            foreach ($tasks_list as $col_tasks) {
                if ($col_tasks) {
                    foreach ($col_tasks as $t) {
                        $flat[] = $t;
                    }
                }
            }
            $this->_load_open_timers_for_task_list($flat);
            $view_data["open_timers_by_task"] = $this->open_timers_by_task;

            $view_data["columns"] = $columns;
            $view_data['column_tasks_count'] = $column_tasks_count;
            $view_data['tasks_list'] = $tasks_list;

            return $this->template->view('projects/tasks/kanban/kanban_view', $view_data);
        }
    }

    /* prepare data for the projuect view's kanban tab  */

    function project_tasks_kanban_data($project_id = 0) {
        validate_numeric_value($project_id);
        $this->init_project_permission_checker($project_id);

        if (!$this->can_view_tasks($project_id)) {
            app_redirect("forbidden");
        }

        $specific_user_id = $this->request->getPost('specific_user_id');

        $options = array(
            "specific_user_id" => $specific_user_id,
            "project_id" => $project_id,
            "assigned_to" => $this->request->getPost('assigned_to'),
            "milestone_id" => $this->request->getPost('milestone_id'),
            "priority_id" => $this->request->getPost('priority_id'),
            "deadline" => $this->request->getPost('deadline'),
            "search" => $this->request->getPost('search'),
            "unread_status_user_id" => $this->login_user->id,
            "show_assigned_tasks_only_user_id" => $this->show_assigned_tasks_only_user_id(),
            "quick_filter" => $this->request->getPost('quick_filter'),
            "custom_field_filter" => $this->prepare_custom_field_filter_values("tasks", $this->login_user->is_admin, $this->login_user->user_type)
        );

        $view_data['can_edit_tasks'] = $this->can_edit_tasks();
        $view_data['project_id'] = $project_id;

        $max_sort = $this->request->getPost('max_sort');
        $column_id = $this->request->getPost('kanban_column_id');

        if ($column_id) {
            //load only signle column data. load more.. 
            $options["get_after_max_sort"] = $max_sort;
            $options["status_id"] = $column_id;
            $options["limit"] = 100;
            $view_data["tasks"] = $this->Tasks_model->get_kanban_details($options)->getResult();
            $this->_load_open_timers_for_task_list($view_data["tasks"]);
            $view_data["open_timers_by_task"] = $this->open_timers_by_task;

            return $this->template->view('projects/tasks/kanban/kanban_column_items', $view_data);
        } else {
            //load initial data. full view.
            $task_count_query_options = $options;
            $task_count_query_options["return_task_counts_only"] = true;
            $task_counts = $this->Tasks_model->get_kanban_details($task_count_query_options)->getResult();
            $column_tasks_count = [];
            foreach ($task_counts as $task_count) {
                $column_tasks_count[$task_count->status_id] = $task_count->tasks_count;
            }

            // Project view kanban is unfiltered (retained from original scope)
            $exclude_status_ids = $this->get_removed_task_status_ids($project_id);
            $statuses = $this->Task_status_model->get_details(array("hide_from_kanban" => 0, "exclude_status_ids" => $exclude_status_ids));

            $view_data["total_columns"] = $statuses->resultID->num_rows;
            $columns = $statuses->getResult();

            $tasks_list = array();

            foreach ($columns as $column) {
                $status_id = $column->id;

                //find the tasks if there is any task
                if (get_array_value($column_tasks_count, $status_id)) {
                    $options["status_id"] = $status_id;
                    $options["limit"] = 15;

                    $tasks_list[$status_id] = $this->Tasks_model->get_kanban_details($options)->getResult();
                }
            }

            $flat = array();
            foreach ($tasks_list as $col_tasks) {
                if ($col_tasks) {
                    foreach ($col_tasks as $t) {
                        $flat[] = $t;
                    }
                }
            }
            $this->_load_open_timers_for_task_list($flat);
            $view_data["open_timers_by_task"] = $this->open_timers_by_task;

            $view_data["columns"] = $columns;
            $view_data['column_tasks_count'] = $column_tasks_count;
            $view_data['tasks_list'] = $tasks_list;
            return $this->template->view('projects/tasks/kanban/kanban_view', $view_data);
        }
    }

    function set_task_comments_as_read($task_id = 0) {
        if ($task_id) {
            validate_numeric_value($task_id);
            $this->Tasks_model->set_task_comments_as_read($task_id, $this->login_user->id);
        }
    }

    function task_view($task_id = 0) {
        validate_numeric_value($task_id);
        $view_type = "";

        if ($task_id) { //details page
            $view_type = "details";
        } else { //modal view
            $task_id = $this->request->getPost('id');
        }

        $model_info = $this->Tasks_model->get_details(array("id" => $task_id))->getRow();
        if (!$model_info->id) {
            show_404();
        }
        $this->init_project_permission_checker($model_info->project_id);
        $this->init_project_settings($model_info->project_id);

        if (!$this->can_view_tasks($model_info->project_id, $task_id)) {
            app_redirect("forbidden");
        }

        $view_data = $this->_initialize_all_related_data_of_project($model_info->project_id, $model_info->collaborators, $model_info->labels);

        $view_data['show_assign_to_dropdown'] = true;
        if ($this->login_user->user_type == "client" && !get_setting("client_can_assign_tasks")) {
            $view_data['show_assign_to_dropdown'] = false;
        }

        $view_data['can_edit_tasks'] = $this->can_edit_tasks();
        $view_data['can_edit_task_status'] = $this->can_edit_task_status($model_info);
        $view_data['can_mark_task_done'] = function_exists('can_user_mark_task_done') ? can_user_mark_task_done($model_info, $this->login_user) : true;
        $view_data['can_reopen_done_task'] = function_exists('can_user_reopen_done_task') ? can_user_reopen_done_task($model_info, $this->login_user) : true;
        $view_data['can_comment_on_tasks'] = $this->can_comment_on_tasks();

        $view_data['model_info'] = $model_info;
        $view_data['collaborators'] = $this->_get_collaborators($model_info->collaborator_list, false);

        $view_data['labels'] = make_labels_view_data($model_info->labels_list);

        $options = array("task_id" => (int) $model_info->id, "login_user_id" => $this->login_user->id);
        $view_data['comments'] = $this->Project_comments_model->get_details($options)->getResult();
        $view_data['task_id'] = (int) $model_info->id;

        $view_data['custom_fields_list'] = $this->Custom_fields_model->get_combined_details("tasks", $task_id, $this->login_user->is_admin, $this->login_user->user_type)->getResult();

        $view_data['pinned_comments'] = $this->Pin_comments_model->get_details(array("task_id" => $task_id, "pinned_by" => $this->login_user->id))->getResult();

        //get checklist items
        $checklist_items_array = array();
        $checklist_items = $this->Checklist_items_model->get_details(array("task_id" => $task_id))->getResult();
        foreach ($checklist_items as $checklist_item) {
            $checklist_items_array[] = $this->_make_checklist_item_row($checklist_item);
        }
        $view_data["checklist_items"] = json_encode($checklist_items_array);

        //get sub tasks
        $sub_tasks_array = array();
        $sub_tasks = $this->Tasks_model->get_details(array("parent_task_id" => $task_id))->getResult();
        foreach ($sub_tasks as $sub_task) {
            $sub_tasks_array[] = $this->_make_sub_task_row($sub_task);
        }
        $view_data["sub_tasks"] = json_encode($sub_tasks_array);
        $view_data["total_sub_tasks"] = $this->Tasks_model->count_sub_task_status(array("parent_task_id" => $task_id));
        $view_data["completed_sub_tasks"] = $this->Tasks_model->count_sub_task_status(array("parent_task_id" => $task_id, "status_id" => 3));

        $view_data["show_timer"] = get_setting("module_project_timesheet") ? true : false;

        if ($this->login_user->user_type === "client") {
            $view_data["show_timer"] = false;
        }

        //disable the start timer button if user has any timer in this project or if it's an another project and the setting is disabled
        $view_data["disable_timer"] = false;
        $user_has_any_timer = $this->Timesheets_model->user_has_any_timer($this->login_user->id);
        if ($user_has_any_timer && !get_setting("users_can_start_multiple_timers_at_a_time")) {
            $view_data["disable_timer"] = true;
        }

        $timer = $this->Timesheets_model->get_task_timer_info($task_id, $this->login_user->id)->getRow();
        if ($timer) {
            $view_data['timer_status'] = "open";
        } else {
            $view_data['timer_status'] = "";
        }

        // Phase 18: show every open timer on this task to anyone who can open it
        $view_data['running_timers'] = array();
        if (get_setting("module_project_timesheet")) {
            $view_data['running_timers'] = $this->Timesheets_model->get_open_timers_for_task($task_id);
        }

        $view_data['project_id'] = $model_info->project_id;

        $view_data['can_create_tasks'] = $this->can_create_tasks();

        $view_data['parent_task_title'] = $this->Tasks_model->get_one($model_info->parent_task_id)->title;

        $view_data["view_type"] = $view_type;

        $view_data["blocked_by"] = $this->_make_dependency_tasks_view_data($this->_get_all_dependency_for_this_task_specific($model_info->blocked_by, $task_id, "blocked_by"), $task_id, "blocked_by");
        $view_data["blocking"] = $this->_make_dependency_tasks_view_data($this->_get_all_dependency_for_this_task_specific($model_info->blocking, $task_id, "blocking"), $task_id, "blocking");

        $view_data["project_deadline"] = $this->_get_project_deadline_for_task($model_info->project_id);

        //count total worked hours in a task
        $timesheet_options = array("project_id" => $model_info->project_id, "task_id" => $model_info->id);

        //get allowed member ids
        $members = $this->_get_members_to_manage_timesheet();
        if ($members != "all" && $this->login_user->user_type == "staff") {
            //if user has permission to access all members, query param is not required
            //client can view all timesheet
            $timesheet_options["allowed_members"] = $members;
        }

        $info = $this->Timesheets_model->count_total_time($timesheet_options);
        $view_data["total_task_hours"] = convert_seconds_to_time_format($info->timesheet_total);
        $view_data["show_timesheet_info"] = $this->can_view_timesheet($model_info->project_id);

        if ($view_type == "details") {
            return $this->template->rander('projects/tasks/view', $view_data);
        } else {
            return $this->template->view('projects/tasks/view', $view_data);
        }
    }

    private function _get_project_deadline_for_task($project_id) {
        $project_deadline_date = "";
        $project_deadline = $this->Projects_model->get_one($project_id)->deadline;
        if (get_setting("task_deadline_should_be_before_project_deadline") && is_date_exists($project_deadline)) {
            $project_deadline_date = format_to_date($project_deadline, false);
        }

        return $project_deadline_date;
    }

    private function _initialize_all_related_data_of_project($project_id = 0, $collaborators = "", $task_labels = "") {
        //we have to check if any defined project exists, then go through with the project id
        if ($project_id) {
            $this->init_project_permission_checker($project_id);

            $related_data = $this->get_all_related_data_of_project($project_id, $collaborators, $task_labels);

            $view_data['milestones_dropdown'] = $related_data["milestones_dropdown"];
            $view_data['assign_to_dropdown'] = $related_data["assign_to_dropdown"];
            $view_data['collaborators_dropdown'] = $related_data["collaborators_dropdown"];
            $view_data['label_suggestions'] = $related_data["label_suggestions"];
        } else {
            $view_data["projects_dropdown"] = $this->_get_projects_dropdown();

            //we have to show an empty dropdown when there is no project_id defined
            $view_data['milestones_dropdown'] = array(array("id" => "", "text" => "-"));
            $view_data['assign_to_dropdown'] = array(array("id" => "", "text" => "-"));
            $view_data['collaborators_dropdown'] = array();
            $view_data['label_suggestions'] = array();
        }

        $task_points = array();
        for ($i = 1; $i <= get_setting("task_point_range"); $i++) {
            if ($i == 1) {
                $task_points[$i] = $i . " " . app_lang('point');
            } else {
                $task_points[$i] = $i . " " . app_lang('points');
            }
        }

        $view_data['points_dropdown'] = $task_points;

        $exclude_status_ids = $this->get_removed_task_status_ids($project_id);
        $changes_status_id = function_exists('get_changes_task_status_id') ? (int) get_changes_task_status_id() : 0;
        if ($changes_status_id) {
            $exclude_status_ids = $exclude_status_ids ? ($exclude_status_ids . "," . $changes_status_id) : (string) $changes_status_id;
        }
        $view_data['statuses'] = $this->Task_status_model->get_details(array("exclude_status_ids" => $exclude_status_ids))->getResult();

        $priorities = $this->Task_priority_model->get_details()->getResult();
        $priorities_dropdown = array(array("id" => "", "text" => "-"));
        foreach ($priorities as $priority) {
            $priorities_dropdown[] = array("id" => $priority->id, "text" => $priority->title);
        }

        $view_data['priorities_dropdown'] = $priorities_dropdown;

        return $view_data;
    }

    /* task add/edit modal */

    function task_modal_form() {
        $id = $this->request->getPost('id');
        $add_type = $this->request->getPost('add_type');
        $last_id = $this->request->getPost('last_id');
        $ticket_id = $this->request->getPost('ticket_id');

        $model_info = $this->Tasks_model->get_one($id);
        $project_id = $this->request->getPost('project_id') ? $this->request->getPost('project_id') : $model_info->project_id;

        $final_project_id = $project_id;
        if ($add_type == "multiple" && $last_id) {
            //we've to show the lastly added information if it's the operation of adding multiple tasks
            $model_info = $this->Tasks_model->get_one($last_id);

            //if we got lastly added task id, then we have to initialize all data of that in order to make dropdowns
            $final_project_id = $model_info->project_id;
        }

        $view_data = $this->_initialize_all_related_data_of_project($final_project_id, $model_info->collaborators, $model_info->labels);

        if ($id) {
            if (!$this->can_edit_tasks()) {
                app_redirect("forbidden");
            }
        } else {
            if (!$this->can_create_tasks($project_id ? true : false)) {
                app_redirect("forbidden");
            }
        }

        $view_data['model_info'] = $model_info;
        $view_data["projects_dropdown"] = $this->_get_projects_dropdown(); //projects dropdown is necessary on add multiple tasks
        $view_data["add_type"] = $add_type;
        $done_check_task = ($id && !$this->request->getPost('is_clone'))
            ? $model_info
            : (object) array("project_id" => $project_id, "created_by" => $this->login_user->id);
        $view_data['can_mark_task_done'] = function_exists('can_user_mark_task_done') ? can_user_mark_task_done($done_check_task, $this->login_user) : true;
        $view_data['project_id'] = $project_id;
        $view_data['ticket_id'] = $ticket_id;

        $view_data['show_assign_to_dropdown'] = true;
        if ($this->login_user->user_type == "client") {
            if (!get_setting("client_can_assign_tasks")) {
                $view_data['show_assign_to_dropdown'] = false;
            }
        } else {
            //set default assigne to for new tasks
            if (!$id && !$view_data['model_info']->assigned_to) {
                $view_data['model_info']->assigned_to = $this->login_user->id;
            }
        }

        $view_data["custom_fields"] = $this->Custom_fields_model->get_combined_details("tasks", $view_data['model_info']->id, $this->login_user->is_admin, $this->login_user->user_type)->getResult();

        //clone task
        $is_clone = $this->request->getPost('is_clone');
        $view_data['is_clone'] = $is_clone;

        $view_data['view_type'] = $this->request->getPost("view_type");

        $view_data['has_checklist'] = $this->Checklist_items_model->get_details(array("task_id" => $id))->resultID->num_rows;
        $view_data['has_sub_task'] = count($this->Tasks_model->get_all_where(array("parent_task_id" => $id, "deleted" => 0))->getResult());

        $view_data["project_deadline"] = $this->_get_project_deadline_for_task($project_id);

        if (!$id && !$is_clone && !($add_type == "multiple" && $last_id)) {
            $point_range = (int) get_setting("task_point_range");
            $default_points = 5;
            if ($point_range > 0 && $point_range < 5) {
                $default_points = $point_range;
            }
            $view_data['model_info']->points = $default_points;
        }

        return $this->template->view('projects/tasks/modal_form', $view_data);
    }

    private function get_all_related_data_of_project($project_id, $collaborators = "", $task_labels = "") {

        if ($project_id) {

            //get milestone dropdown
            $milestones = $this->Milestones_model->get_details(array("project_id" => $project_id, "deleted" => 0))->getResult();
            $milestones_dropdown = array(array("id" => "", "text" => "-"));
            foreach ($milestones as $milestone) {
                $milestones_dropdown[] = array("id" => $milestone->id, "text" => $milestone->title);
            }

            //get project members and collaborators dropdown
            $show_client_contacts = $this->can_access_clients();
            if ($this->login_user->user_type === "client" && get_setting("client_can_assign_tasks")) {
                $show_client_contacts = true;
            }
            $project_members = $this->Project_members_model->get_project_members_dropdown_list($project_id, array(), $show_client_contacts, true)->getResult();
            $project_members_dropdown = array(array("id" => "", "text" => "-"));
            $collaborators_dropdown = array();
            $collaborators_array = $collaborators ? explode(",", $collaborators) : array();
            foreach ($project_members as $member) {
                $project_members_dropdown[] = array("id" => $member->user_id, "text" => $member->member_name);

                //if there is already any inactive user in collaborators list
                //we've to show the user(s) for furthur operation
                if (in_array($member->user_id, $collaborators_array) || $member->member_status == "active") {
                    $collaborators_dropdown[] = array("id" => $member->user_id, "text" => $member->member_name);
                }
            }

            //get labels suggestion
            $label_suggestions = $this->make_labels_dropdown("task", $task_labels);

            return array(
                "milestones_dropdown" => $milestones_dropdown,
                "assign_to_dropdown" => $project_members_dropdown,
                "collaborators_dropdown" => $collaborators_dropdown,
                "label_suggestions" => $label_suggestions
            );
        }
    }

    /* get all related data of selected project */

    function get_all_related_data_of_selected_project($project_id) {

        if ($project_id) {
            validate_numeric_value($project_id);
            $related_data = $this->get_all_related_data_of_project($project_id);

            echo json_encode(array(
                "milestones_dropdown" => $related_data["milestones_dropdown"],
                "assign_to_dropdown" => $related_data["assign_to_dropdown"],
                "collaborators_dropdown" => $related_data["collaborators_dropdown"],
                "label_suggestions" => $related_data["label_suggestions"],
            ));
        }
    }

    private function _validate_task_status_transition($task_info, $new_status_id) {
        $done_status_id = function_exists('get_done_task_status_id') ? (int) get_done_task_status_id() : 0;
        $changes_status_id = function_exists('get_changes_task_status_id') ? (int) get_changes_task_status_id() : 0;
        $old_status_id = is_object($task_info) ? (int) ($task_info->status_id ?? 0) : 0;
        $new_status_id = (int) $new_status_id;

        if ($changes_status_id && $new_status_id === $changes_status_id && get_setting("task_review_workflow_enabled")) {
            return app_lang("changes_status_can_only_be_set_via_review_queue");
        }
        if ($done_status_id && $new_status_id === $done_status_id && $old_status_id !== $done_status_id && function_exists('can_user_mark_task_done') && !can_user_mark_task_done($task_info, $this->login_user)) {
            return app_lang("only_creator_or_admin_can_mark_task_done");
        }
        if ($done_status_id && $old_status_id === $done_status_id && $new_status_id !== $done_status_id && function_exists('can_user_reopen_done_task') && !can_user_reopen_done_task($task_info, $this->login_user)) {
            return app_lang("only_creator_or_admin_can_mark_task_done");
        }
        return "";
    }

    private function _stop_user_timers_if_moved_to_review($task_id, $old_status_id, $new_status_id, $now = "") {
        $in_review_status_id = function_exists('get_in_review_task_status_id') ? (int) get_in_review_task_status_id() : 0;
        if (!$in_review_status_id || (int) $new_status_id !== $in_review_status_id || (int) $old_status_id === $in_review_status_id) {
            return 0;
        }
        if (!$now) {
            $now = get_current_utc_time();
        }
        return $this->Timesheets_model->stop_open_timers_for_task_user(
            $task_id,
            $this->login_user->id,
            $now,
            app_lang("timer_stopped_because_sent_for_review")
        );
    }

    /* insert/upadate/clone a task */

    function save_task() {

        $project_id = $this->request->getPost('project_id');
        $id = $this->request->getPost('id');
        $add_type = $this->request->getPost('add_type');
        $ticket_id = $this->request->getPost('ticket_id');
        $now = get_current_utc_time();

        $is_clone = $this->request->getPost('is_clone');
        $main_task_id = "";
        if ($is_clone && $id) {
            $main_task_id = $id; //store main task id to get items later
            $id = ""; //on cloning task, save as new
        }

        $this->init_project_permission_checker($project_id);

        if ($id) {
            if (!$this->can_edit_tasks()) {
                app_redirect("forbidden");
            }
        } else {
            if (!$this->can_create_tasks()) {
                app_redirect("forbidden");
            }
        }

        $existing_edit_task = $id ? $this->Tasks_model->get_one($id) : null;
        $preserve_existing_recurring = ($id && $existing_edit_task && (!get_setting("enable_recurring_option_for_tasks") || !empty($existing_edit_task->recurring_task_id)));

        $start_date = $this->request->getPost('start_date');
        $assigned_to = $this->request->getPost('assigned_to');
        $collaborators = $this->request->getPost('collaborators');
        $recurring = $this->request->getPost('recurring') ? 1 : 0;
        $repeat_every = $this->request->getPost('repeat_every');
        $repeat_type = $this->request->getPost('repeat_type');
        $no_of_cycles = $this->request->getPost('no_of_cycles');
        $status_id = $this->request->getPost('status_id');
        $priority_id = $this->request->getPost('priority_id');

        $data = array(
            "title" => $this->request->getPost('title'),
            "description" => $this->request->getPost('description'),
            "project_id" => $project_id,
            "milestone_id" => $this->request->getPost('milestone_id'),
            "points" => $this->request->getPost('points'),
            "status_id" => $status_id,
            "priority_id" => $priority_id ? $priority_id : 0,
            "labels" => $this->request->getPost('labels'),
            "start_date" => $start_date,
            "deadline" => $this->request->getPost('deadline'),
            "end_time" => $this->request->getPost('end_time'),
        );

        if (!$preserve_existing_recurring) {
            $data["recurring"] = $recurring;
            $data["repeat_every"] = $repeat_every ? $repeat_every : 0;
            $data["repeat_type"] = $repeat_type ? $repeat_type : NULL;
            $data["no_of_cycles"] = $no_of_cycles ? $no_of_cycles : 0;
        }

        if (!$id) {
            $data["created_date"] = $now;
            $data["status_changed_at"] = $now; // status set at creation
            $this->set_task_created_by($data);

            $data["sort"] = $this->Tasks_model->get_next_sort_value($project_id, $status_id);
        }

        if ($ticket_id) {
            $data["ticket_id"] = $ticket_id;
        }

        //clint can't save the assign to and collaborators
        if ($this->login_user->user_type == "client") {
            if (get_setting("client_can_assign_tasks")) {
                $data["assigned_to"] = $assigned_to;
            } else if (!$id) { //it's new data to save
                $data["assigned_to"] = 0;
            }

            $data["collaborators"] = "";
        } else {
            $data["assigned_to"] = $assigned_to;
            $data["collaborators"] = $collaborators;
        }

        $data = clean_data($data);

        //set null value after cleaning the data
        if (!$data["start_date"]) {
            $data["start_date"] = NULL;
        }

        if (!$data["deadline"]) {
            $data["deadline"] = NULL;
            $data["end_time"] = NULL;
        } else if (!empty($data["end_time"])) {
            $data["end_time"] = convert_time_to_24hours_format($data["end_time"]);
        } else {
            $data["end_time"] = NULL;
        }

        // Content Calendar task link validation
        if ($this->request->getPost('cc_link_switch')) {
            helper('content_calendar');
            $cc_val_err = cc_validate_task_link(
                $this->request->getPost('cc_item_id'),
                $this->request->getPost('cc_duplicate_confirmed'),
                $this->login_user
            );
            if ($cc_val_err) {
                echo json_encode(array("success" => false, 'message' => $cc_val_err));
                return false;
            }
        } else if ($this->request->getPost('cc_manual_content_type') !== null) {
            $manual_type = trim((string) $this->request->getPost('cc_manual_content_type'));
            if ($manual_type !== '') {
                helper('content_calendar');
                $valid_types = cc_get_all_content_types();
                if (!in_array($manual_type, $valid_types, true)) {
                    echo json_encode(array("success" => false, 'message' => 'Invalid content type'));
                    return false;
                }
            }
        }

        // start_date is required
        if (empty($data["start_date"])) {
            echo json_encode(array("success" => false, 'message' => app_lang('field_required') . " (" . app_lang('start_date') . ")"));
            return false;
        }

        // deadline is required
        if (empty($data["deadline"])) {
            echo json_encode(array("success" => false, 'message' => app_lang('field_required') . " (" . app_lang('deadline') . ")"));
            return false;
        }

        // end_time is required
        $raw_end_time = trim((string) $this->request->getPost('end_time'));
        if ($raw_end_time === "" || $raw_end_time === "00:00" || $raw_end_time === "00:00:00" || strtoupper($raw_end_time) === "12:00 AM") {
            echo json_encode(array("success" => false, 'message' => app_lang('field_required') . " (" . app_lang('end_time') . ")"));
            return false;
        }

        $formatted_end_time = convert_time_to_24hours_format($raw_end_time);
        if (!$formatted_end_time || $formatted_end_time === "00:00:00") {
            echo json_encode(array("success" => false, 'message' => app_lang('field_required') . " (" . app_lang('end_time') . ")"));
            return false;
        }
        $data["end_time"] = $formatted_end_time;

        //deadline must be greater or equal to start date
        if ($data["start_date"] && $data["deadline"] && $data["deadline"] < $data["start_date"]) {
            echo json_encode(array("success" => false, 'message' => app_lang('deadline_must_be_equal_or_greater_than_start_date')));
            return false;
        }

        if ($id && function_exists("task_points_second_edit_blocked")) {
            ensure_task_points_edited_column();
            $existing_task = $this->Tasks_model->get_one($id);
            if (task_points_second_edit_blocked($existing_task, get_array_value($data, "points"))) {
                echo json_encode(array("success" => false, "message" => app_lang("task_points_second_edit_not_allowed"), "points_second_edit_error" => true));
                return false;
            }
            if ($existing_task && (float) $existing_task->points !== (float) get_array_value($data, "points")) {
                $data["points_edited"] = 1;
            }
        }

        $copy_checklist = $this->request->getPost("copy_checklist");

        $next_recurring_date = "";

        if ($recurring && get_setting("enable_recurring_option_for_tasks")) {
            // Validate: when recurring is enabled, require at least start date or deadline
            if (!$start_date && !$deadline) {
                echo json_encode(array("success" => false, 'message' => app_lang("field_required") . ": " . app_lang("start_date") . " / " . app_lang("deadline"), 'date_required_error' => true));
                return false;
            }

            // Determine date source: prefer start_date, fallback to deadline, then created_date
            $recurring_start_date = $start_date ? $start_date : ($deadline ? $deadline : get_array_value($data, "created_date"));
            $orig_day = (int) date("j", strtotime($recurring_start_date));

            if ($id) {
                //update
                if ($this->request->getPost('next_recurring_date')) { //submitted any recurring date? set it.
                    $next_recurring_date = $this->request->getPost('next_recurring_date');
                    if ($next_recurring_date && get_today_date() >= $next_recurring_date) {
                        echo json_encode(array("success" => false, 'message' => app_lang('past_recurring_date_error_message_title_for_tasks'), 'next_recurring_date_error' => app_lang('past_recurring_date_error_message'), "next_recurring_date_value" => $next_recurring_date));
                        return false;
                    }
                } else {
                    //re-calculate the next recurring date, if any recurring fields has changed.
                    $task_info = $this->Tasks_model->get_one($id);
                    if ($task_info->recurring != $data['recurring'] || $task_info->repeat_every != $data['repeat_every'] || $task_info->repeat_type != $data['repeat_type'] || $task_info->start_date != $data['start_date'] || $task_info->deadline != $data['deadline']) {
                        $next_recurring_date = add_period_to_date($recurring_start_date, $repeat_every, $repeat_type, "Y-m-d", $orig_day);
                        // If calculated date is today or in the past, advance to next future cycle
                        $advance_guard = 0;
                        while ($next_recurring_date && get_today_date() >= $next_recurring_date && $advance_guard < 1000) {
                            $next_recurring_date = add_period_to_date($next_recurring_date, $repeat_every, $repeat_type, "Y-m-d", $orig_day);
                            $advance_guard++;
                        }
                    }
                }
            } else {
                //insert new
                $next_recurring_date = add_period_to_date($recurring_start_date, $repeat_every, $repeat_type, "Y-m-d", $orig_day);
                // If calculated date is today or in the past, advance to next future cycle
                $advance_guard = 0;
                while ($next_recurring_date && get_today_date() >= $next_recurring_date && $advance_guard < 1000) {
                    $next_recurring_date = add_period_to_date($next_recurring_date, $repeat_every, $repeat_type, "Y-m-d", $orig_day);
                    $advance_guard++;
                }
            }
        }

        $old_status_id_for_timer = 0;

        //save status changing time for edit mode
        if ($id) {
            $task_info = $this->Tasks_model->get_one($id);
            $old_status_id_for_timer = (int) $task_info->status_id;
            $done_status_id = function_exists('get_done_task_status_id') ? (int) get_done_task_status_id() : 0;
            $in_review_status_id = function_exists('get_in_review_task_status_id') ? (int) get_in_review_task_status_id() : 0;
            $changes_status_id = function_exists('get_changes_task_status_id') ? (int) get_changes_task_status_id() : 0;

            $status_err = $this->_validate_task_status_transition($task_info, $status_id);
            if ($status_err !== "") {
                echo json_encode(array("success" => false, 'message' => $status_err));
                return false;
            }

            if ($task_info->status_id !== $status_id) {
                $data["status_changed_at"] = $now;
                if (function_exists('apply_review_stamp_on_status_change')) {
                    apply_review_stamp_on_status_change($task_info, $status_id, $data, $now);
                }
                if (function_exists('apply_task_points_review_rules_on_status_change')) {
                    apply_task_points_review_rules_on_status_change($task_info, $status_id, $data, $now);
                }
            }

            $this->check_sub_tasks_statuses($status_id, $id);
        } else {
            $create_status_err = $this->_validate_task_status_transition((object) array("project_id" => $project_id, "created_by" => $this->login_user->id, "status_id" => 0), $status_id);
            if ($create_status_err !== "") {
                echo json_encode(array("success" => false, 'message' => $create_status_err));
                return false;
            }
            $in_review_status_id = function_exists('get_in_review_task_status_id') ? (int) get_in_review_task_status_id() : 0;
            if ($in_review_status_id && (int) $status_id === $in_review_status_id && get_setting("task_review_workflow_enabled")) {
                $data["submitted_for_review_at"] = $now;
            }
        }

        $save_id = $this->Tasks_model->ci_save($data, $id);
        if ($save_id) {
            // Phase 17: create-as-In-review/Done needs task id before timer lock can run
            if (!$id && function_exists("lock_task_points_review_rules")) {
                $created_task = $this->Tasks_model->get_one($save_id);
                if ($created_task && $created_task->id) {
                    $created_in_review_id = function_exists('get_in_review_task_status_id') ? (int) get_in_review_task_status_id() : 0;
                    $created_done_id = function_exists('get_done_task_status_id') ? (int) get_done_task_status_id() : 0;
                    $created_status = (int) $created_task->status_id;
                    if (($created_in_review_id && $created_status === $created_in_review_id)
                        || ($created_done_id && $created_status === $created_done_id)) {
                        $lock_data = array();
                        lock_task_points_review_rules($created_task, $lock_data, $now);
                        if (!empty($lock_data)) {
                            $this->Tasks_model->ci_save($lock_data, $save_id);
                        }
                    }
                }
            }

            if ($is_clone && $main_task_id) {
                //clone task checklist
                if ($copy_checklist) {
                    $checklist_items = $this->Checklist_items_model->get_all_where(array("task_id" => $main_task_id, "deleted" => 0))->getResult();
                    foreach ($checklist_items as $checklist_item) {
                        //prepare new checklist data
                        $checklist_item_data = (array) $checklist_item;
                        unset($checklist_item_data["id"]);
                        $checklist_item_data['task_id'] = $save_id;

                        $checklist_item = $this->Checklist_items_model->ci_save($checklist_item_data);
                    }
                }

                //clone sub tasks
                if ($this->request->getPost("copy_sub_tasks")) {
                    $sub_tasks = $this->Tasks_model->get_all_where(array("parent_task_id" => $main_task_id, "deleted" => 0))->getResult();
                    foreach ($sub_tasks as $sub_task) {
                        //prepare new sub task data
                        $sub_task_data = (array) $sub_task;

                        unset($sub_task_data["id"]);
                        unset($sub_task_data["blocked_by"]);
                        unset($sub_task_data["blocking"]);

                        $sub_task_data['status_id'] = 1;
                        $sub_task_data['parent_task_id'] = $save_id;
                        $sub_task_data['created_date'] = $now;
                        $sub_task_data['status_changed_at'] = $now;
                        $this->set_task_created_by($sub_task_data);

                        $sub_task_data["sort"] = $this->Tasks_model->get_next_sort_value($sub_task_data["project_id"], $sub_task_data['status_id']);
        
                        $sub_task_save_id = $this->Tasks_model->ci_save($sub_task_data);

                        //clone sub task checklist
                        if ($copy_checklist) {
                            $checklist_items = $this->Checklist_items_model->get_all_where(array("task_id" => $sub_task->id, "deleted" => 0))->getResult();
                            foreach ($checklist_items as $checklist_item) {
                                //prepare new checklist data
                                $checklist_item_data = (array) $checklist_item;
                                unset($checklist_item_data["id"]);
                                $checklist_item_data['task_id'] = $sub_task_save_id;

                                $this->Checklist_items_model->ci_save($checklist_item_data);
                            }
                        }
                    }
                }
            }

            //save next recurring date 
            if (!$preserve_existing_recurring) {
                if ($next_recurring_date) {
                    $recurring_task_data = array(
                        "next_recurring_date" => $next_recurring_date
                    );
                    $this->Tasks_model->save_reminder_date($recurring_task_data, $save_id);
                } else if (!$recurring && $id) {
                    $recurring_task_data = array(
                        "next_recurring_date" => null
                    );
                    $this->Tasks_model->save_reminder_date($recurring_task_data, $save_id);
                }
            }

            // if created from ticket then save the task id
            if ($ticket_id) {
                $data = array("task_id" => $save_id);
                $this->Tickets_model->ci_save($data, $ticket_id);
            }

            $activity_log_id = get_array_value($data, "activity_log_id");

            $new_activity_log_id = save_custom_fields("tasks", $save_id, $this->login_user->is_admin, $this->login_user->user_type, $activity_log_id);

            if ($id) {
                //updated
                if (get_setting("task_review_workflow_enabled") && isset($task_info) && $task_info->status_id !== $status_id) {
                    if ((int) $status_id === $in_review_status_id) {
                        log_notification("project_task_sent_for_review", array("project_id" => $project_id, "task_id" => $save_id), $this->login_user->id);
                    } else if ((int) $status_id === $changes_status_id) {
                        log_notification("project_task_changes_requested", array("project_id" => $project_id, "task_id" => $save_id), $this->login_user->id);
                    }
                }
                log_notification("project_task_updated", array("project_id" => $project_id, "task_id" => $save_id, "activity_log_id" => $new_activity_log_id ? $new_activity_log_id : $activity_log_id));
            } else {
                //created
                log_notification("project_task_created", array("project_id" => $project_id, "task_id" => $save_id));

                //save uploaded files as comment
                $target_path = get_setting("timeline_file_path");
                $files_data = move_files_from_temp_dir_to_permanent_dir($target_path, "project_comment");

                if ($files_data && $files_data != "a:0:{}") {
                    $comment_data = array(
                        "created_by" => $this->login_user->id,
                        "created_at" => $now,
                        "project_id" => $project_id,
                        "task_id" => $save_id
                    );

                    $comment_data = clean_data($comment_data);

                    $comment_data["files"] = $files_data; //don't clean serilized data

                    $this->Project_comments_model->save_comment($comment_data);
                }
            }

            // Content Calendar task link hook
            $link_warning = "";
            try {
                helper('content_calendar');
                if (!$id && $this->request->getPost('cc_link_switch')) {
                    $link_res = cc_link_task_to_item($save_id, $this->request->getPost('cc_item_id'), $this->login_user);
                    if (empty($link_res['success'])) {
                        log_message('error', 'Content link failed for task #' . $save_id . ': ' . get_array_value($link_res, 'message'));
                        $link_warning = "Task saved, but the content link failed";
                    }
                } else if ($this->request->getPost('cc_manual_content_type') !== null) {
                    $existing_link = cc_get_task_link_info($save_id);
                    if (!$existing_link || empty($existing_link->is_linked)) {
                        $manual_type = trim((string) $this->request->getPost('cc_manual_content_type'));
                        $link_res = cc_save_manual_task_type($save_id, $manual_type, $this->login_user);
                        if (empty($link_res['success'])) {
                            log_message('error', 'Manual content type failed for task #' . $save_id . ': ' . get_array_value($link_res, 'message'));
                        }
                    }
                }
            } catch (\Throwable $e) {
                log_message('error', 'Content Calendar task link hook error: ' . $e->getMessage());
            }

            // Task department and sub-department metadata hook
            try {
                helper('task_rules');
                if (function_exists('task_rules_tables_exist') && task_rules_tables_exist()) {
                    $task_dept = $this->request->getPost('task_department');
                    $task_sub_dept = $this->request->getPost('task_sub_department');
                    $task_rule_id = $this->request->getPost('task_rule_id');
                    $task_suggested_pts = $this->request->getPost('task_suggested_points');

                    $Task_meta_model = model("App\Models\Task_meta_model");
                    if ($is_clone && $main_task_id && $task_dept === null) {
                        $orig_meta = $Task_meta_model->get_by_task_id($main_task_id);
                        if ($orig_meta && $orig_meta->department) {
                            $Task_meta_model->save_meta($save_id, array(
                                'department' => $orig_meta->department,
                                'sub_department' => $orig_meta->sub_department,
                                'rule_id' => $orig_meta->rule_id,
                                'suggested_points' => $orig_meta->suggested_points
                            ));
                        }
                    } else if ($task_dept !== null) {
                        $Task_meta_model->save_meta($save_id, array(
                            'department' => $task_dept,
                            'sub_department' => $task_sub_dept,
                            'rule_id' => $task_rule_id,
                            'suggested_points' => $task_suggested_pts
                        ));
                    }
                }
            } catch (\Throwable $e) {
                log_message('error', 'Task rules meta hook error: ' . $e->getMessage());
            }

            $stopped_timers_count = ($id && $old_status_id_for_timer !== (int) $status_id)
                ? $this->_stop_user_timers_if_moved_to_review($save_id, $old_status_id_for_timer, $status_id, $now)
                : 0;

            $row_variants = $this->_task_row_variants($save_id);
            $success_message = $link_warning ? $link_warning : app_lang('record_saved');
            $response = array("success" => true, "data" => $row_variants["data"], "all_tasks_data" => $row_variants["all_tasks_data"], 'id' => $save_id, 'message' => $success_message, "add_type" => $add_type);
            if ($stopped_timers_count > 0) {
                $response["timer_stopped_for_review"] = true;
                $response["timer_stopped_message"] = app_lang("timer_stopped_because_sent_for_review");
            }
            echo json_encode($response);
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
        }
    }

    function match_task_rule() {
        if ($this->login_user->user_type !== "staff") {
            echo json_encode(array("success" => false, "message" => app_lang("forbidden")));
            return false;
        }

        helper('task_rules');
        $department = $this->request->getPost('department');
        $sub_department = $this->request->getPost('sub_department');
        $title = $this->request->getPost('title');
        $content_type = $this->request->getPost('content_type');
        $content_text = $this->request->getPost('content_text');
        $simulate_time = $this->request->getPost('simulate_time');
        $mode = $this->request->getPost('mode');

        if ($mode === 'search' && function_exists('task_rules_search_suggestions')) {
            $result = task_rules_search_suggestions($department, $sub_department, $title, array(
                'browse' => (bool) $this->request->getPost('browse'),
                'selected_rule_id' => (int) $this->request->getPost('selected_rule_id'),
                'base_time' => $simulate_time
            ));
            echo json_encode(array_merge(array("success" => true, "mode" => "search"), $result));
            return;
        }

        $result = task_rules_match($department, $sub_department, $title, $content_type, $content_text, $simulate_time);

        echo json_encode(array_merge(array("success" => true), $result));
    }

    //parent task can't be marked as done if there is any sub task which is not done yet
    private function check_sub_tasks_statuses($status_id = 0, $parent_task_id = 0) {
        if ($status_id !== "3") {
            //parent task isn't marking as done
            return true;
        }

        $sub_tasks = $this->Tasks_model->get_details(array("parent_task_id" => $parent_task_id, "deleted" => 0))->getResult();

        foreach ($sub_tasks as $sub_task) {
            if ($sub_task->status_id !== "3") {
                //this sub task isn't done yet, show error and exit
                echo json_encode(array("success" => false, 'message' => app_lang("parent_task_completing_error_message")));
                exit();
            }
        }
    }

    function save_sub_task() {
        $project_id = $this->request->getPost('project_id');
        $parent_task_id = $this->request->getPost('parent_task_id');

        $this->validate_submitted_data(array(
            "project_id" => "required|numeric",
            "parent_task_id" => "required|numeric"
        ));

        $this->init_project_permission_checker($project_id);
        if (!$this->can_create_tasks()) {
            app_redirect("forbidden");
        }

        $parent_task = $this->Tasks_model->get_one($parent_task_id);
        if (!$parent_task || !$parent_task->id || $parent_task->project_id != $project_id) {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
            return false;
        }

        $milestone_id = $this->request->getPost('milestone_id');
        if (!$milestone_id) {
            $milestone_id = $parent_task->milestone_id;
        }

        $created_now = get_current_utc_time();
        $data = array(
            "title" => $this->request->getPost('sub-task-title'),
            "project_id" => $project_id,
            "milestone_id" => $milestone_id,
            "parent_task_id" => $parent_task_id,
            "status_id" => 1,
            "created_date" => $created_now,
            "status_changed_at" => $created_now,
            "start_date" => $parent_task->start_date ? $parent_task->start_date : $created_now,
            "deadline" => $parent_task->deadline ? $parent_task->deadline : $created_now,
            "end_time" => ($parent_task->end_time && $parent_task->end_time !== "00:00:00") ? $parent_task->end_time : NULL,
            "priority_id" => $parent_task->priority_id ? $parent_task->priority_id : 0,
            "labels" => $parent_task->labels,
        );
        $this->set_task_created_by($data);

        //inherit assignee and collaborators from the parent task
        if ($this->login_user->user_type == "client") {
            if (get_setting("client_can_assign_tasks")) {
                $data["assigned_to"] = $parent_task->assigned_to;
            } else {
                $data["assigned_to"] = 0;
            }
            $data["collaborators"] = "";
        } else {
            $data["assigned_to"] = $parent_task->assigned_to;
            $data["collaborators"] = $parent_task->collaborators;
        }

        $data = clean_data($data);

        if (!$data["start_date"]) {
            $data["start_date"] = NULL;
        }

        if (!$data["deadline"]) {
            $data["deadline"] = NULL;
        }
       
        $data["sort"] = $this->Tasks_model->get_next_sort_value($project_id, $data['status_id']);
        
        $save_id = $this->Tasks_model->ci_save($data);

        if ($save_id) {
            log_notification("project_task_created", array("project_id" => $project_id, "task_id" => $save_id));

            $task_info = $this->Tasks_model->get_details(array("id" => $save_id))->getRow();

            $row_variants = $this->_task_row_variants($save_id);
            echo json_encode(array("success" => true, "task_data" => $this->_make_sub_task_row($task_info), "data" => $row_variants["data"], "all_tasks_data" => $row_variants["all_tasks_data"], 'id' => $save_id, 'message' => app_lang('record_saved')));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
        }
    }

    private function _make_sub_task_row($data, $return_type = "row") {

        $checkbox_class = "checkbox-blank";
        $title_class = "";

        if ($data->status_key_name == "done") {
            $checkbox_class = "checkbox-checked";
            $title_class = "text-line-through text-off";
        }

        $status = "";
        $done_status_id = function_exists('get_done_task_status_id') ? (int) get_done_task_status_id() : 0;
        $is_already_done = ($done_status_id && (int) ($data->status_id ?? 0) === $done_status_id) || (($data->status_key_name ?? "") === "done");
        $can_mark_done = !function_exists('can_user_mark_task_done') || can_user_mark_task_done($data, $this->login_user);
        $can_reopen_done = !$is_already_done || !function_exists('can_user_reopen_done_task') || can_user_reopen_done_task($data, $this->login_user);
        if ($this->can_edit_task_status($data) && $can_mark_done && $can_reopen_done) {
            $status = js_anchor("<span class='$checkbox_class mr15 float-start'></span>", array('title' => "", "data-id" => $data->id, "data-value" => $data->status_key_name === "done" ? "1" : "3", "data-act" => "update-sub-task-status-checkbox"));
        } else {
            $status = "<span class='$checkbox_class mr15 float-start'></span>";
        }

        $title = anchor(get_uri("projects/task_view/$data->id"), $data->title, array("class" => "font-13", "target" => "_blank"));

        $status_label = "<span class='float-end'><span class='badge mt0' style='background: $data->status_color;'>" . ($data->status_key_name ? app_lang($data->status_key_name) : $data->status_title) . "</span></span>";

        if ($return_type == "data") {
            return $status . $title . $status_label;
        }

        return "<div class='list-group-item mb5 b-a rounded sub-task-row' data-id='$data->id'>" . $status . $title . $status_label . "</div>";
    }

    /* upadate a task status */

    function save_task_status($id = 0) {
        validate_numeric_value($id);
        $task_info = $this->Tasks_model->get_details(array("id" => $id))->getRow();
        if (!$task_info || empty($task_info->id)) {
            app_redirect("forbidden");
        }

        $this->init_project_permission_checker($task_info->project_id);
        if (!$this->can_edit_task_status($task_info)) {
            app_redirect("forbidden");
        }

        $status_id = $this->request->getPost('value');
        if (!$status_id || !is_numeric($status_id)) {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
            return false;
        }
        $status_id = (int) $status_id;
        $status_info = $this->Task_status_model->get_one($status_id);
        if (!$status_info || empty($status_info->id) || !empty($status_info->deleted)) {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
            return false;
        }

        $data = array(
            "status_id" => $status_id
        );

        $done_status_id = function_exists('get_done_task_status_id') ? (int) get_done_task_status_id() : 0;
        $in_review_status_id = function_exists('get_in_review_task_status_id') ? (int) get_in_review_task_status_id() : 0;
        $changes_status_id = function_exists('get_changes_task_status_id') ? (int) get_changes_task_status_id() : 0;

        $status_err = $this->_validate_task_status_transition($task_info, $status_id);
        if ($status_err !== "") {
            echo json_encode(array("success" => false, 'message' => $status_err));
            return false;
        }

        $this->check_sub_tasks_statuses($status_id, $id);

        $old_status_id = (int) $task_info->status_id;
        $now = get_current_utc_time();

        if ($old_status_id !== $status_id) {
            $data["status_changed_at"] = $now;
            if (function_exists('apply_review_stamp_on_status_change')) {
                apply_review_stamp_on_status_change($task_info, $status_id, $data, $now);
            }
            if (function_exists('apply_task_points_review_rules_on_status_change')) {
                apply_task_points_review_rules_on_status_change($task_info, $status_id, $data, $now);
            }
        }

        $save_id = $this->Tasks_model->ci_save($data, $id);

        if ($save_id) {
            $stopped_timers_count = ($old_status_id !== $status_id)
                ? $this->_stop_user_timers_if_moved_to_review($save_id, $old_status_id, $status_id, $now)
                : 0;
            $task_info = $this->Tasks_model->get_details(array("id" => $id))->getRow();
            $is_sub_task_update = ($this->request->getPost("type") == "sub_task");
            $row_variants = $is_sub_task_update ? null : $this->_task_row_variants($save_id);
            $response = array(
                "success" => true,
                "data" => $is_sub_task_update ? $this->_make_sub_task_row($task_info, "data") : $row_variants["data"],
                'id' => $save_id,
                "message" => app_lang('record_saved'),
                "status_color" => $task_info->status_color
            );
            if ($row_variants) {
                $response["all_tasks_data"] = $row_variants["all_tasks_data"];
            }
            if ($stopped_timers_count > 0) {
                $response["timer_stopped_for_review"] = true;
                $response["timer_stopped_message"] = app_lang("timer_stopped_because_sent_for_review");
            }
            echo json_encode($response);

            if (get_setting("task_review_workflow_enabled")) {
                if ((int) $status_id === $in_review_status_id) {
                    log_notification("project_task_sent_for_review", array("project_id" => $task_info->project_id, "task_id" => $save_id), $this->login_user->id);
                } else if ((int) $status_id === $changes_status_id) {
                    log_notification("project_task_changes_requested", array("project_id" => $task_info->project_id, "task_id" => $save_id), $this->login_user->id);
                }
            }

            log_notification("project_task_updated", array("project_id" => $task_info->project_id, "task_id" => $save_id, "activity_log_id" => get_array_value($data, "activity_log_id")));
        } else {
            echo json_encode(array("success" => false, app_lang('error_occurred')));
        }
    }

    function update_task_info($id = 0, $data_field = "") {
        if (!$id) {
            return false;
        }

        validate_numeric_value($id);
        if (function_exists("ensure_task_points_edited_column")) {
            ensure_task_points_edited_column();
        }
        $task_info = $this->Tasks_model->get_one($id);
        $this->init_project_permission_checker($task_info->project_id);

        if (!$this->can_edit_tasks()) {
            app_redirect("forbidden");
        }

        $value = $this->request->getPost('value');

        //deadline must be greater or equal to start date
        if ($data_field == "deadline" && $task_info->start_date && $value < $task_info->start_date) {
            echo json_encode(array("success" => false, 'message' => app_lang('deadline_must_be_equal_or_greater_than_start_date')));
            return false;
        }

        if ($data_field == "points" && function_exists("task_points_second_edit_blocked") && task_points_second_edit_blocked($task_info, $value)) {
            echo json_encode(array("success" => false, "message" => app_lang("task_points_second_edit_not_allowed")));
            return false;
        }

        $data = array(
            $data_field => $value
        );

        if ($data_field == "points" && (float) $task_info->points !== (float) $value) {
            $data["points_edited"] = 1;
        }

        $old_status_id = (int) $task_info->status_id;
        $now = get_current_utc_time();

        if ($data_field === "status_id") {
            $done_status_id = function_exists('get_done_task_status_id') ? (int) get_done_task_status_id() : 0;
            $in_review_status_id = function_exists('get_in_review_task_status_id') ? (int) get_in_review_task_status_id() : 0;
            $changes_status_id = function_exists('get_changes_task_status_id') ? (int) get_changes_task_status_id() : 0;

            $status_err = $this->_validate_task_status_transition($task_info, $value);
            if ($status_err !== "") {
                echo json_encode(array("success" => false, 'message' => $status_err));
                return false;
            }

            if ($old_status_id !== (int) $value) {
                $data["status_changed_at"] = $now;
                if (function_exists('apply_review_stamp_on_status_change')) {
                    apply_review_stamp_on_status_change($task_info, $value, $data, $now);
                }
                if (function_exists('apply_task_points_review_rules_on_status_change')) {
                    apply_task_points_review_rules_on_status_change($task_info, $value, $data, $now);
                }
            }

            $this->check_sub_tasks_statuses($value, $id);
        }

        $save_id = $this->Tasks_model->ci_save($data, $id);
        if (!$save_id) {
            echo json_encode(array("success" => false, app_lang('error_occurred')));
            return false;
        }

        $stopped_timers_count = 0;
        if ($data_field === "status_id") {
            if ($old_status_id !== (int) $value) {
                $stopped_timers_count = $this->_stop_user_timers_if_moved_to_review($save_id, $old_status_id, $value, $now);
            }
            if (get_setting("task_review_workflow_enabled")) {
                if ((int) $value === $in_review_status_id) {
                    log_notification("project_task_sent_for_review", array("project_id" => $task_info->project_id, "task_id" => $save_id), $this->login_user->id);
                } else if ((int) $value === $changes_status_id) {
                    log_notification("project_task_changes_requested", array("project_id" => $task_info->project_id, "task_id" => $save_id), $this->login_user->id);
                }
            }
        }

        $task_info = $this->Tasks_model->get_details(array("id" => $save_id))->getRow(); //get data after save

        $row_variants = $this->_task_row_variants($save_id);
        $success_array = array("success" => true, "data" => $row_variants["data"], "all_tasks_data" => $row_variants["all_tasks_data"], 'id' => $save_id, "message" => app_lang('record_saved'));
        if ($stopped_timers_count > 0) {
            $success_array["timer_stopped_for_review"] = true;
            $success_array["timer_stopped_message"] = app_lang("timer_stopped_because_sent_for_review");
        }

        if ($data_field == "assigned_to") {
            $success_array["assigned_to_avatar"] = get_avatar($task_info->assigned_to_avatar);
            $success_array["assigned_to_id"] = $task_info->assigned_to;
        }

        if ($data_field == "labels") {
            $success_array["labels"] = $task_info->labels_list ? make_labels_view_data($task_info->labels_list) : "<span class='text-off'>" . app_lang("add") . " " . app_lang("label") . "<span>";
        }

        if ($data_field == "milestone_id") {
            $success_array["milestone_id"] = $task_info->milestone_id;
        }

        if ($data_field == "points") {
            $success_array["points"] = $task_info->points;
        }

        if ($data_field == "status_id") {
            $success_array["status_color"] = $task_info->status_color;
        }

        if ($data_field == "priority_id") {
            $success_array["priority_pill"] = "<span class='sub-task-icon priority-badge' style='background: $task_info->priority_color'><i data-feather='$task_info->priority_icon' class='icon-14'></i></span> ";
        }

        if ($data_field == "collaborators") {
            $success_array["collaborators"] = $task_info->collaborator_list ? $this->_get_collaborators($task_info->collaborator_list, false) : "<span class='text-off'>" . app_lang("add") . " " . app_lang("collaborators") . "<span>";
        }

        if ($data_field == "start_date" || $data_field == "deadline") {
            $date = "-";
            if (is_date_exists($task_info->$data_field)) {
                $date = format_to_date($task_info->$data_field, false);
            }
            $success_array["date"] = $date;
        }

        echo json_encode($success_array);

        log_notification("project_task_updated", array("project_id" => $task_info->project_id, "task_id" => $save_id, "activity_log_id" => get_array_value($data, "activity_log_id")));
    }

    /* upadate a task status */

    function save_task_sort_and_status() {
        $this->validate_submitted_data(array(
            "id" => "required|numeric"
        ));

        $id = (int) $this->request->getPost('id');
        $task_info = $this->Tasks_model->get_one($id);
        if (!$task_info || empty($task_info->id) || !empty($task_info->deleted)) {
            app_redirect("forbidden");
        }

        $this->init_project_permission_checker($task_info->project_id);
        if (!$this->can_edit_task_status($task_info)) {
            app_redirect("forbidden");
        }

        $status_id = $this->request->getPost('status_id');
        $done_status_id = function_exists('get_done_task_status_id') ? (int) get_done_task_status_id() : 0;
        $in_review_status_id = function_exists('get_in_review_task_status_id') ? (int) get_in_review_task_status_id() : 0;
        $changes_status_id = function_exists('get_changes_task_status_id') ? (int) get_changes_task_status_id() : 0;

        if ($status_id !== null && $status_id !== "") {
            if (!is_numeric($status_id)) {
                echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
                return false;
            }
            $status_id = (int) $status_id;
            $status_info = $this->Task_status_model->get_one($status_id);
            if (!$status_info || empty($status_info->id) || !empty($status_info->deleted)) {
                echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
                return false;
            }

            $status_err = $this->_validate_task_status_transition($task_info, $status_id);
            if ($status_err !== "") {
                echo json_encode(array("success" => false, 'message' => $status_err));
                return false;
            }

            $this->check_sub_tasks_statuses($status_id, $id);
        }

        $sort = $this->request->getPost('sort');
        $data = array(
            "sort" => is_numeric($sort) ? (int) $sort : (int) $task_info->sort
        );

        $old_status_id = (int) $task_info->status_id;
        $now = get_current_utc_time();

        if ($status_id) {
            $data["status_id"] = $status_id;

            if ($old_status_id !== $status_id) {
                $data["status_changed_at"] = $now;
                if (function_exists('apply_review_stamp_on_status_change')) {
                    apply_review_stamp_on_status_change($task_info, $status_id, $data, $now);
                }
                if (function_exists('apply_task_points_review_rules_on_status_change')) {
                    apply_task_points_review_rules_on_status_change($task_info, $status_id, $data, $now);
                }
            }
        }

        $save_id = $this->Tasks_model->ci_save($data, $id);

        if ($save_id) {
            $stopped_timers_count = 0;
            if ($status_id) {
                if ($old_status_id !== (int) $status_id) {
                    $stopped_timers_count = $this->_stop_user_timers_if_moved_to_review($save_id, $old_status_id, $status_id, $now);
                }
                if (get_setting("task_review_workflow_enabled")) {
                    if ((int) $status_id === $in_review_status_id) {
                        log_notification("project_task_sent_for_review", array("project_id" => $task_info->project_id, "task_id" => $save_id), $this->login_user->id);
                    } else if ((int) $status_id === $changes_status_id) {
                        log_notification("project_task_changes_requested", array("project_id" => $task_info->project_id, "task_id" => $save_id), $this->login_user->id);
                    }
                }
                log_notification("project_task_updated", array("project_id" => $task_info->project_id, "task_id" => $save_id, "activity_log_id" => get_array_value($data, "activity_log_id")));
            }
            $response = array("success" => true, "id" => $save_id);
            if ($stopped_timers_count > 0) {
                $response["timer_stopped_for_review"] = true;
                $response["timer_stopped_message"] = app_lang("timer_stopped_because_sent_for_review");
            }
            echo json_encode($response);
        } else {
            echo json_encode(array("success" => false, app_lang('error_occurred')));
        }
    }

    /* delete or undo a task */

    function delete_task() {

        $id = $this->request->getPost('id');
        validate_numeric_value($id);
        $info = $this->Tasks_model->get_one($id);

        if (!$info->id) {
            echo json_encode(array("success" => false, 'message' => app_lang('record_cannot_be_deleted')));
            return false;
        }

        $this->init_project_permission_checker($info->project_id);

        if (!$this->can_view_tasks($info->project_id, $info->id)) {
            echo json_encode(array("success" => false, 'message' => app_lang('forbidden')));
            return false;
        }

        if (!$this->can_delete_this_task($info)) {
            echo json_encode(array("success" => false, 'message' => app_lang('forbidden')));
            return false;
        }

        if ($this->Tasks_model->delete_task_and_sub_items($id)) {
            echo json_encode(array("success" => true, 'message' => app_lang('record_deleted')));

            $task_info = $this->Tasks_model->get_one($id);
            log_notification("project_task_deleted", array("project_id" => $task_info->project_id, "task_id" => $id));

            try {
                app_hooks()->do_action("app_hook_data_delete", array(
                    "id" => $id,
                    "table" => get_db_prefix() . "tasks"
                ));
            } catch (\Exception $ex) {
                log_message('error', '[ERROR] {exception}', ['exception' => $ex]);
            }
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('record_cannot_be_deleted')));
        }
    }

    /* list of tasks, prepared for datatable  */

    function tasks_list_data($project_id = 0) {
        validate_numeric_value($project_id);
        $this->init_project_permission_checker($project_id);

        if (!$this->can_view_tasks($project_id)) {
            app_redirect("forbidden");
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $custom_fields = $this->Custom_fields_model->get_available_fields_for_table("tasks", $this->login_user->is_admin, $this->login_user->user_type);

        $milestone_id = $this->request->getPost('milestone_id');

        $quick_filter = $this->request->getPost('quick_filter');
        if ($quick_filter) {
            $status = "";
        } else {
            $status = $this->request->getPost('status_id') ? implode(",", $this->request->getPost('status_id')) : "";
        }

        $options = array(
            "project_id" => $project_id,
            "assigned_to" => $this->request->getPost('assigned_to'),
            "deadline" => $this->request->getPost('deadline'),
            "status_ids" => $status,
            "milestone_id" => $milestone_id,
            "priority_id" => $this->request->getPost('priority_id'),
            "custom_fields" => $custom_fields,
            "unread_status_user_id" => $this->login_user->id,
            "show_assigned_tasks_only_user_id" => $this->show_assigned_tasks_only_user_id(),
            "quick_filter" => $quick_filter,
            "task_points_month" => $this->request->getPost('task_points_month') ?: $this->request->getPost('month'),
            "custom_field_filter" => $this->prepare_custom_field_filter_values("tasks", $this->login_user->is_admin, $this->login_user->user_type)
        );

        $all_options = append_server_side_filtering_commmon_params($options);
        $this->_apply_task_list_all_limit($all_options);

        $result = $this->Tasks_model->get_details($all_options);

        //by this, we can handel the server side or client side from the app table prams.
        if (get_array_value($all_options, "server_side")) {
            if (is_array($result)) {
                $list_data = get_array_value($result, "data");
            } else if (is_object($result) && method_exists($result, 'getResult')) {
                $list_data = $result->getResult();
                $result = array();
            } else {
                $list_data = array();
                $result = array();
            }
        } else {
            if (is_object($result) && method_exists($result, 'getResult')) {
                $list_data = $result->getResult();
            } else if (is_array($result)) {
                $list_data = get_array_value($result, "data");
            } else {
                $list_data = array();
            }
            $result = array();
        }

        if (!is_array($result)) {
            $result = array();
        }

        if (!is_iterable($list_data)) {
            $list_data = array();
        }

        $this->_load_open_timers_for_task_list($list_data);
        $this->_load_created_times_for_task_list($list_data);

        $result_data = array();
        foreach ($list_data as $data) {
            $result_data[] = $this->_make_task_row($data, $custom_fields);
        }

        $this->_attach_task_point_summary($result, $options);
        if (get_array_value($all_options, "export_all")) {
            $result_data = array_merge($result_data, $this->_task_export_point_summary_rows($options, $result, $custom_fields));
        }
        $result["data"] = $result_data;

        echo json_encode($result);
    }

    /* list of tasks, prepared for datatable  */

    function my_tasks_list_data($is_widget = 0) {
        $this->access_only_team_members();

        $project_id = $this->request->getPost('project_id');

        $this->init_project_permission_checker($project_id);

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $specific_user_id = $this->request->getPost('specific_user_id');

        $custom_fields = $this->Custom_fields_model->get_available_fields_for_table("tasks", $this->login_user->is_admin, $this->login_user->user_type);

        $quick_filter = $this->request->getPost('quick_filter');
        if ($quick_filter) {
            $status = "";
        } else {
            $status = $this->request->getPost('status_id') ? implode(",", $this->request->getPost('status_id')) : "";
        }

        $options = array(
            "specific_user_id" => $specific_user_id,
            "created_by" => $this->request->getPost('created_by'),
            "project_id" => $project_id,
            "milestone_id" => $this->request->getPost('milestone_id'),
            "priority_id" => $this->request->getPost('priority_id'),
            "deadline" => $this->request->getPost('deadline'),
            "deadline_from" => $this->request->getPost('deadline_from'),
            "deadline_to" => $this->request->getPost('deadline_to'),
            "created_from" => $this->request->getPost('created_from'),
            "created_to" => $this->request->getPost('created_to'),
            "custom_fields" => $custom_fields,
            "project_status" => "open",
            "status_ids" => $status,
            "unread_status_user_id" => $this->login_user->id,
            "show_assigned_tasks_only_user_id" => $this->show_assigned_tasks_only_user_id(),
            "quick_filter" => $quick_filter,
            "task_points_month" => $this->request->getPost('task_points_month') ?: $this->request->getPost('month'),
            "custom_field_filter" => $this->prepare_custom_field_filter_values("tasks", $this->login_user->is_admin, $this->login_user->user_type)
        );

        if ($is_widget) {
            $todo_status_id = $this->Task_status_model->get_one_where(array("key_name" => "done", "deleted" => 0));
            if ($todo_status_id) {
                $options["exclude_status_id"] = $todo_status_id->id;
                $options["specific_user_id"] = $this->login_user->id;
            }
        }

        if (!$this->can_manage_all_projects()) {
            $options["project_member_id"] = $this->login_user->id; //don't show all tasks to non-admin users
        }

        $all_options = append_server_side_filtering_commmon_params($options);
        $this->_apply_task_list_all_limit($all_options);

        $result = $this->Tasks_model->get_details($all_options);

        //by this, we can handel the server side or client side from the app table prams.
        if (get_array_value($all_options, "server_side")) {
            if (is_array($result)) {
                $list_data = get_array_value($result, "data");
            } else if (is_object($result) && method_exists($result, 'getResult')) {
                $list_data = $result->getResult();
                $result = array();
            } else {
                $list_data = array();
                $result = array();
            }
        } else {
            if (is_object($result) && method_exists($result, 'getResult')) {
                $list_data = $result->getResult();
            } else if (is_array($result)) {
                $list_data = get_array_value($result, "data");
            } else {
                $list_data = array();
            }
            $result = array();
        }

        if (!is_array($result)) {
            $result = array();
        }

        if (!is_iterable($list_data)) {
            $list_data = array();
        }

        $this->_load_open_timers_for_task_list($list_data);
        $this->_load_created_times_for_task_list($list_data);

        $result_data = array();
        foreach ($list_data as $data) {
            $result_data[] = $this->_make_task_row($data, $custom_fields, !$is_widget);
        }

        $this->_attach_task_point_summary($result, $options);
        if (get_array_value($all_options, "export_all")) {
            $result_data = array_merge($result_data, $this->_task_export_point_summary_rows($options, $result, $custom_fields, !$is_widget));
        }
        $result["data"] = $result_data;

        echo json_encode($result);
    }

    private function _attach_task_point_summary(&$result, $options = array()) {
        $user_id = get_array_value($options, "specific_user_id");
        if (!$user_id) {
            $user_id = get_array_value($options, "assigned_to");
        }
        if (!$user_id) {
            $user_id = $this->login_user->id;
        }

        $header_summary = get_user_task_points_header_summary($user_id, $options);
        $solo_overall = $header_summary["solo_overall"];
        $solo_earned = $header_summary["solo_earned"];
        $collab_overall = $header_summary["collab_overall"];
        $collab_earned = $header_summary["collab_earned"];
        $total_earned_score = $header_summary["score"];

        $given = ($solo_overall || $collab_overall) ? ($solo_overall + $collab_overall) : (isset($result["total_given_points"]) ? (float) $result["total_given_points"] : 0);
        $gained = $total_earned_score;
        $from = get_array_value($options, "created_from");
        $to = get_array_value($options, "created_to");

        $result["solo_overall_points"] = $solo_overall;
        $result["solo_earned_points"] = $solo_earned;
        $result["solo_overall_points_label"] = $header_summary["solo_overall_label"];
        $result["solo_earned_points_label"] = $header_summary["solo_earned_label"];
        $result["collab_overall_points"] = $collab_overall;
        $result["collab_earned_points"] = $collab_earned;
        $result["collab_overall_points_label"] = $header_summary["collab_overall_label"];
        $result["collab_earned_points_label"] = $header_summary["collab_earned_label"];
        $result["total_earned_score"] = $total_earned_score;
        $result["total_earned_score_label"] = $header_summary["score_label"];
        $result["held_points"] = isset($header_summary["held_points"]) ? (float) $header_summary["held_points"] : 0;
        $result["held_points_label"] = isset($header_summary["held_points_label"]) ? $header_summary["held_points_label"] : "0";

        $result["total_given_points"] = $given;
        $result["total_gained_points"] = $gained;
        $result["total_given_points_label"] = format_task_point_value($given);
        $result["total_gained_points_label"] = format_task_point_value($gained);
        $result["todo_count"] = isset($result["todo_count"]) ? (int) $result["todo_count"] : 0;
        $result["in_progress_count"] = isset($result["in_progress_count"]) ? (int) $result["in_progress_count"] : 0;
        $result["in_review_count"] = isset($result["in_review_count"]) ? (int) $result["in_review_count"] : 0;
        $result["changes_count"] = isset($result["changes_count"]) ? (int) $result["changes_count"] : 0;
        $result["done_count"] = isset($result["done_count"]) ? (int) $result["done_count"] : 0;
        $result["date_filter_applied"] = ($from && $to) ? true : false;
        $result["date_from_label"] = $from ? format_to_date($from, false) : "";
        $result["date_to_label"] = $to ? format_to_date($to, false) : "";
        $result["date_range_label"] = ($from && $to)
            ? sprintf(app_lang("filtered_date_range"), $result["date_from_label"], $result["date_to_label"])
            : "";
        $result["export_total_label"] = app_lang("total");
        $result["export_total_task_points_label"] = app_lang("total_task_points");
        $result["export_total_gained_points_label"] = app_lang("gained_points");

        $user_id = get_array_value($options, "specific_user_id");
        if (!$user_id) {
            $user_id = get_array_value($options, "assigned_to");
        }
        if (!$user_id) {
            $user_id = $this->login_user->id;
        }

        $current_month = parse_task_points_month();
        $previous_month_number = $current_month["month"] - 1;
        $previous_year = $current_month["year"];
        if ($previous_month_number < 1) {
            $previous_month_number = 12;
            $previous_year--;
        }

        $this_month_gained = get_user_monthly_task_points($user_id, $current_month["year"], $current_month["month"]);
        $previous_month_gained = get_user_monthly_task_points($user_id, $previous_year, $previous_month_number);

        $result["this_month_gained_points"] = (float) $this_month_gained;
        $result["this_month_gained_points_label"] = format_task_point_value($this_month_gained);
        $result["previous_month_gained_points"] = (float) $previous_month_gained;
        $result["previous_month_gained_points_label"] = format_task_point_value($previous_month_gained);
        $result["this_month_gained_points_title"] = app_lang("this_month_gained_points") . " (" . date("F Y", strtotime($current_month["value"] . "-01")) . ")";
        $result["previous_month_gained_points_title"] = app_lang("previous_month_gained_points") . " (" . date("F Y", strtotime(sprintf("%04d-%02d-01", $previous_year, $previous_month_number))) . ")";
    }

    /**
     * When the UI length selector is set to "All" (-1), cap per-page server load at 200 rows.
     */
    private function _apply_task_list_all_limit(&$all_options) {
        if (get_array_value($all_options, "server_side") && !get_array_value($all_options, "export_all")) {
            $requested_limit = $this->request->getPost("limit");
            if ($requested_limit === null || $requested_limit === "") {
                $requested_limit = $this->request->getPost("length");
            }
            if ((string) $requested_limit === "-1") {
                $all_options["limit"] = 200;
            }
        }
    }

    private function _task_export_point_summary_rows($options, $result, $custom_fields = array(), $include_status_export_columns = false) {
        $custom_count = is_array($custom_fields) ? count($custom_fields) : 0;
        $column_count = 18 + $custom_count + ($include_status_export_columns ? 2 : 0); // 0-16 data + gained_score + actual_point + options
        $gained_points_column = $include_status_export_columns ? 16 : 14;

        $blank_row = function () use ($column_count) {
            return array_fill(0, $column_count, "");
        };

        $make_row = function ($label, $points_value = "", $gained_value = "") use ($blank_row, $gained_points_column) {
            $row = $blank_row();
            $row[1] = "";
            $row[2] = $label;
            $row[3] = $points_value;
            $row[$gained_points_column] = $gained_value;
            return $row;
        };

        $rows = array();
        $rows[] = $blank_row();
        $rows[] = $make_row(app_lang("total_score") ? app_lang("total_score") : "Total Score", "", get_array_value($result, "total_earned_score_label"));
        $rows[] = $make_row("Solo (Earned / Overall)", "", get_array_value($result, "solo_earned_points_label") . " / " . get_array_value($result, "solo_overall_points_label"));
        $rows[] = $make_row("Collab (Earned / Overall)", "", get_array_value($result, "collab_earned_points_label") . " / " . get_array_value($result, "collab_overall_points_label"));
        $rows[] = $make_row(app_lang("total_task_points"), get_array_value($result, "total_given_points_label"), "");
        $rows[] = $make_row(app_lang("total_gained_points"), "", get_array_value($result, "total_gained_points_label"));
        $rows[] = $make_row(get_array_value($result, "previous_month_gained_points_title"), "", get_array_value($result, "previous_month_gained_points_label"));
        $rows[] = $make_row(get_array_value($result, "this_month_gained_points_title"), "", get_array_value($result, "this_month_gained_points_label"));

        return $rows;
    }

    /**
     * Batch-load open timers for visible task ids (one query).
     */
    private function _load_open_timers_for_task_list($list_data) {
        $this->open_timers_by_task = array();
        if (!get_setting("module_project_timesheet") || !is_iterable($list_data)) {
            return;
        }
        $ids = array();
        foreach ($list_data as $data) {
            if (isset($data->id)) {
                $ids[] = (int) $data->id;
            }
        }
        if (!$ids) {
            return;
        }
        $rows = $this->Timesheets_model->get_open_timers_for_tasks($ids);
        if (function_exists("index_open_timers_by_task_id")) {
            $this->open_timers_by_task = index_open_timers_by_task_id($rows);
        }
    }

    /**
     * Batch-load earliest task created timestamps from rise_activity_logs for visible task ids (one query).
     */
    private function _load_created_times_for_task_list($list_data) {
        $this->task_created_times_by_id = array();
        if (!is_iterable($list_data)) {
            return;
        }

        $ids = array();
        foreach ($list_data as $data) {
            if (isset($data->id) && $data->id) {
                // If task already has a valid created_at in rise_tasks, no need to query activity logs
                if (empty($data->created_at) || !is_date_exists($data->created_at) || $data->created_at == "0000-00-00 00:00:00") {
                    $ids[] = (int) $data->id;
                }
            }
        }

        if (!$ids) {
            return;
        }

        $db = db_connect('default');
        $activity_logs_table = $db->prefixTable('activity_logs');
        $chunks = array_chunk($ids, 1000);

        foreach ($chunks as $chunk) {
            $ids_string = implode(",", $chunk);
            $sql = "SELECT log_type_id, MIN(created_at) AS created_at 
                    FROM $activity_logs_table 
                    WHERE deleted=0 AND log_type='task' AND action='created' AND log_type_id IN ($ids_string) 
                    GROUP BY log_type_id";
            $rows = $db->query($sql)->getResult();

            foreach ($rows as $row) {
                $this->task_created_times_by_id[$row->log_type_id] = $row->created_at;
            }
        }
    }

    /* return a row of task list table */

    private function _task_row_data($id, $include_status_export_columns = false) {
        $variants = $this->_task_row_variants($id);
        return $variants[$include_status_export_columns ? "all_tasks_data" : "data"];
    }

    private function _task_row_variants($id) {
        $custom_fields = $this->Custom_fields_model->get_available_fields_for_table("tasks", $this->login_user->is_admin, $this->login_user->user_type);

        $options = array("id" => $id, "custom_fields" => $custom_fields);
        $data = $this->Tasks_model->get_details($options)->getRow();

        $this->init_project_permission_checker($data->project_id);
        $this->_load_open_timers_for_task_list(array($data));
        $this->_load_created_times_for_task_list(array($data));

        return array(
            "data" => $this->_make_task_row($data, $custom_fields, false),
            "all_tasks_data" => $this->_make_task_row($data, $custom_fields, true)
        );
    }

    /* prepare a row of task list table */

    private function _make_task_row($data, $custom_fields, $include_status_export_columns = false) {
        $unread_comments_class = "";
        $icon = "";
        if (isset($data->unread) && $data->unread && $data->unread != "0") {
            $unread_comments_class = "unread-comments-of-tasks";
            $icon = "<i data-feather='message-circle' class='icon-16 ml5 unread-comments-of-tasks-icon'></i>";
        }

        $title = "";
        $main_task_id = "#" . $data->id;

        if ($data->parent_task_id) {
            //this is a sub task
            $title = "<span class='sub-task-icon mr5' title='" . app_lang("sub_task") . "'><i data-feather='git-merge' class='icon-14'></i></span>";
        }

        $toggle_sub_task_icon = "";

        if (!empty($data->sub_task_count)) {
            $toggle_sub_task_icon = "<span class='filter-sub-task-button clickable ml5' title='" . app_lang("show_sub_tasks") . "' main-task-id= '$main_task_id'><i data-feather='filter' class='icon-16'></i></span>";
        }

        $title .= modal_anchor(get_uri("projects/task_view"), $data->title . $icon, array("title" => app_lang('task_info') . " #$data->id", "data-post-id" => $data->id, "class" => $unread_comments_class, "data-modal-lg" => "1"));

        $open_timers = get_array_value($this->open_timers_by_task, (int) $data->id);
        if ($open_timers && function_exists("get_task_running_timer_list_indicator_html")) {
            $title .= get_task_running_timer_list_indicator_html($open_timers);
        }

        $task_labels = make_labels_view_data($data->labels_list, true);

        $title .= "<span class='float-end ml5'>" . $task_labels . $toggle_sub_task_icon . "</span>";

        $task_point = get_task_points_badge_html($data, array("compact" => true, "show_reason" => true));

        if ($data->priority_id) {
            $title .= "<span class='float-end' title='" . app_lang('priority') . "'>
                            <span class='sub-task-icon priority-badge' style='background: $data->priority_color'><i data-feather='$data->priority_icon' class='icon-14'></i></span><span class='small'> $data->priority_title</span>
                      </span>";
        }

        $project_title = anchor(get_uri("projects/view/" . $data->project_id), $data->project_title);

        $milestone_title = "-";
        if ($data->milestone_title) {
            $milestone_title = $data->milestone_title;
        }

        $assigned_to = "-";

        if ($data->assigned_to) {
            $image_url = get_avatar($data->assigned_to_avatar);
            $assigned_to_user = "<span class='avatar avatar-xs mr10'><img src='$image_url' alt='...'></span> $data->assigned_to_user";
            $assigned_to = get_team_member_profile_link($data->assigned_to, $assigned_to_user);

            if ($data->user_type == "staff") {
                $assigned_to = get_team_member_profile_link($data->assigned_to, $assigned_to_user);
            } else {
                $assigned_to = get_client_contact_profile_link($data->assigned_to, $assigned_to_user);
            }
        }


        $collaborators = $this->_get_collaborators($data->collaborator_list);

        if (!$collaborators) {
            $collaborators = "-";
        }


        $checkbox_class = "checkbox-blank";
        if ($data->status_key_name === "done") {
            $checkbox_class = "checkbox-checked";
        }

        $status_changed_html = function_exists("task_status_changed_at_html")
            ? task_status_changed_at_html(isset($data->status_changed_at) ? $data->status_changed_at : null)
            : "";

        $done_status_id = function_exists('get_done_task_status_id') ? (int) get_done_task_status_id() : 0;
        $is_already_done = ($done_status_id && (int) ($data->status_id ?? 0) === $done_status_id) || (($data->status_key_name ?? "") === "done");
        $can_mark_done = !function_exists('can_user_mark_task_done') || can_user_mark_task_done($data, $this->login_user);
        $can_reopen_done = !$is_already_done || !function_exists('can_user_reopen_done_task') || can_user_reopen_done_task($data, $this->login_user);

        if ($this->can_edit_task_status($data) && $can_reopen_done) {
            //show changeable status checkbox and link to team members
            if ($can_mark_done) {
                $check_status = js_anchor("<span class='$checkbox_class mr15 float-start'></span>", array('title' => "", "class" => "js-task", "data-id" => $data->id, "data-value" => $data->status_key_name === "done" ? "1" : "3", "data-act" => "update-task-status-checkbox")) . $data->id;
            } else {
                $non_clickable_checkbox = ($checkbox_class == "checkbox-blank") ? "checkbox-un-checked" : $checkbox_class;
                $check_status = "<span class='$non_clickable_checkbox mr15 float-start'></span> " . $data->id;
            }
            $status_label = js_anchor($data->status_key_name ? app_lang($data->status_key_name) : $data->status_title, array('title' => "", "class" => "", "data-id" => $data->id, "data-value" => $data->status_id, "data-can-mark-done" => ($can_mark_done ? "1" : "0"), "data-act" => "update-task-status"));
            $status = "<div class='task-status-cell'>" . $status_label . $status_changed_html . "</div>";
        } else {
            //don't show clickable checkboxes/status to client
            if ($checkbox_class == "checkbox-blank") {
                $checkbox_class = "checkbox-un-checked";
            }
            $check_status = "<span class='$checkbox_class mr15 float-start'></span> " . $data->id;
            $status_label = "<span class='tasks-status-label'>" . ($data->status_key_name ? app_lang($data->status_key_name) : $data->status_title) . "</span>";
            $status = "<div class='task-status-cell'>" . $status_label . $status_changed_html . "</div>";
        }



        $deadline_text = "-";
        if ($data->deadline && is_date_exists($data->deadline)) {
            $deadline_text = format_task_deadline_with_end_time($data->deadline, isset($data->end_time) ? $data->end_time : "");
            if (get_my_local_time("Y-m-d") > $data->deadline && $data->status_id != "3") {
                $deadline_text = "<span class='text-danger'>" . $deadline_text . "</span> ";
            } else if (get_my_local_time("Y-m-d") == $data->deadline && $data->status_id != "3") {
                $deadline_text = "<span class='text-warning' title='" . app_lang("task_end_time_help_text") . "'>" . $deadline_text . "</span> ";
            }
        }


        $start_date = "-";
        if (is_date_exists($data->start_date)) {
            $start_date = format_to_date($data->start_date, false);
        }

        $creator_name = "-";
        if (!empty($data->created_by_user_name) && empty($data->created_by_user_deleted)) {
            $creator_name = $data->created_by_user_name;
        }

        $created_date = (is_date_exists($data->created_date)) ? format_to_date($data->created_date, false) : "-";

        $created_time = "-";
        $resolved_created_at = null;
        if (!empty($data->created_at) && is_date_exists($data->created_at) && $data->created_at != "0000-00-00 00:00:00") {
            $resolved_created_at = $data->created_at;
        } elseif (isset($this->task_created_times_by_id[$data->id])) {
            $act_created_at = $this->task_created_times_by_id[$data->id];
            if (!empty($act_created_at) && is_date_exists($act_created_at) && $act_created_at != "0000-00-00 00:00:00") {
                $resolved_created_at = $act_created_at;
            }
        }

        if ($resolved_created_at) {
            $created_time = format_to_time($resolved_created_at);
        }

        $created_at = "<div class='task-created-cell'>"
            . "<div class='text-dark font-weight-bold text-truncate' style='color:#1f2937; font-weight:600;' title='" . htmlspecialchars($creator_name) . "'>" . htmlspecialchars($creator_name) . "</div>\n"
            . "<div style='color:#374151;'>" . $created_date . "</div>\n"
            . "<div class='text-dark font-weight-bold' style='color:#1f2937; font-weight:600;'>" . ($created_time ? $created_time : "-") . "</div>"
            . "</div>";

        $gained_points_value = format_task_point_value(get_task_gained_points_value($data));
        $gained_score_value = format_task_point_value(get_task_gained_score_value($data));
        $actual_point_value = format_task_point_value(isset($data->points) ? (float) $data->points : 0);

        $options = "";
        if ($this->can_edit_tasks_in_project($data->project_id)) {
            $options .= modal_anchor(get_uri("projects/task_modal_form"), "<i data-feather='edit' class='icon-16'></i>", array("class" => "edit", "title" => app_lang('edit_task'), "data-post-id" => $data->id));
        }
        if ($this->can_delete_this_task($data)) {
            $options .= js_anchor("<i data-feather='x' class='icon-16'></i>", array('title' => app_lang('delete_task'), "class" => "delete", "data-id" => $data->id, "data-action-url" => get_uri("projects/delete_task"), "data-action" => "delete-confirmation"));
        }

        $row_data = array(
            $data->status_color,
            $check_status,
            $title,
            $task_point,
            $data->start_date,
            $start_date,
            $data->deadline,
            $deadline_text,
            $milestone_title,
            $project_title,
            $assigned_to,
            $collaborators,
            $status
        );

        if ($include_status_export_columns) {
            $status_export_values = $this->_get_task_status_export_values($data);
            $row_data[] = $status_export_values["status"];
            $row_data[] = $status_export_values["status_updated_time"];
        }

        $row_data[] = $created_at;
        $row_data[] = $gained_points_value;
        $row_data[] = $gained_score_value;
        $row_data[] = $actual_point_value;

        foreach ($custom_fields as $field) {
            $cf_id = "cfv_" . $field->id;
            $row_data[] = $this->template->view("custom_fields/output_" . $field->field_type, array("value" => $data->$cf_id));
        }

        $row_data[] = $options;

        return $row_data;
    }

    private function _get_task_status_export_values($data, $now_utc = null) {
        $status = !empty($data->status_key_name) ? app_lang($data->status_key_name) : $data->status_title;
        $changed_at = isset($data->status_changed_at) ? $data->status_changed_at : null;
        $formatted = function_exists("format_task_status_changed_at")
            ? format_task_status_changed_at($changed_at, $now_utc)
            : array("label" => "");

        return array(
            "status" => $status,
            "status_updated_time" => $formatted["label"]
        );
    }

    private function _get_collaborators($collaborator_list, $clickable = true) {
        $collaborators = "";
        if ($collaborator_list) {

            $collaborators_array = explode(",", $collaborator_list);
            foreach ($collaborators_array as $collaborator) {
                $collaborator_parts = explode("--::--", $collaborator);

                $collaborator_id = get_array_value($collaborator_parts, 0);
                $collaborator_name = get_array_value($collaborator_parts, 1);

                $image_url = get_avatar(get_array_value($collaborator_parts, 2));
                $user_type = get_array_value($collaborator_parts, 3);

                $collaboratr_image = "<span class='avatar avatar-xs mr10'><img src='$image_url' alt='...'></span>";

                if ($clickable) {
                    if ($user_type == "staff") {
                        $collaborators .= get_team_member_profile_link($collaborator_id, $collaboratr_image, array("title" => $collaborator_name));
                    } else if ($user_type == "client") {
                        $collaborators .= get_client_contact_profile_link($collaborator_id, $collaboratr_image, array("title" => $collaborator_name));
                    }
                } else {
                    $collaborators .= "<span title='$collaborator_name'>$collaboratr_image</span>";
                }
            }
        }
        return $collaborators;
    }

    /* load comments view */

    function comments($project_id) {
        validate_numeric_value($project_id);
        $this->access_only_team_members();

        $options = array("project_id" => $project_id, "login_user_id" => $this->login_user->id);
        $view_data['comments'] = $this->Project_comments_model->get_details($options)->getResult();
        $view_data['project_id'] = $project_id;
        return $this->template->view("projects/comments/index", $view_data);
    }

    /* load comments view */

    function customer_feedback($project_id) {
        if ($this->login_user->user_type == "staff") {
            if (!($this->login_user->is_admin || $this->has_client_feedback_access_permission())) {
                app_redirect("forbidden");
            }
        }

        validate_numeric_value($project_id);
        $options = array("customer_feedback_id" => $project_id, "login_user_id" => $this->login_user->id); //customer feedback id and project id is same
        $view_data['comments'] = $this->Project_comments_model->get_details($options)->getResult();
        $view_data['customer_feedback_id'] = $project_id;
        $view_data['project_id'] = $project_id;
        return $this->template->view("projects/comments/index", $view_data);
    }

    /* save project comments */

    function save_comment() {
        $id = (int) $this->request->getPost('id');

        $target_path = get_setting("timeline_file_path");
        $files_data = move_files_from_temp_dir_to_permanent_dir($target_path, "project_comment");

        $project_id = (int) $this->request->getPost('project_id');
        $task_id = (int) $this->request->getPost('task_id');
        $file_id = (int) $this->request->getPost('file_id');
        $customer_feedback_id = (int) $this->request->getPost('customer_feedback_id');
        $comment_id = (int) $this->request->getPost('comment_id');
        $description = $this->request->getPost('description');

        if ($comment_id) {
            $parent_comment = $this->Project_comments_model->get_one($comment_id);
            if (!$parent_comment || !$parent_comment->id || !empty($parent_comment->deleted)) {
                echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
                return;
            }
            $project_id = (int) $parent_comment->project_id;
            $task_id = (int) $parent_comment->task_id;
            $file_id = (int) $parent_comment->file_id;
            $customer_feedback_id = (int) $parent_comment->customer_feedback_id;
        }

        if ($task_id) {
            $task_info = $this->Tasks_model->get_one($task_id);
            if (!$task_info || !$task_info->id || !empty($task_info->deleted)) {
                echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
                return;
            }
            $this->init_project_permission_checker($task_info->project_id);
            if (!$this->can_view_tasks($task_info->project_id, $task_id) || !$this->can_comment_on_tasks()) {
                app_redirect("forbidden");
            }
            $project_id = (int) $task_info->project_id;
        }

        if ($customer_feedback_id && $this->login_user->user_type == "staff") {
            if (!($this->login_user->is_admin || $this->has_client_feedback_access_permission())) {
                app_redirect("forbidden");
            }
        }

        $data = array(
            "created_by" => $this->login_user->id,
            "created_at" => get_current_utc_time(),
            "project_id" => $project_id,
            "file_id" => $file_id ? $file_id : 0,
            "task_id" => $task_id ? $task_id : 0,
            "customer_feedback_id" => $customer_feedback_id ? $customer_feedback_id : 0,
            "comment_id" => $comment_id ? $comment_id : 0,
            "description" => $description
        );

        $data = clean_data($data);

        $data["files"] = $files_data; //don't clean serilized data

        $save_id = $this->Project_comments_model->save_comment($data, $id);
        if ($save_id) {
            $response_data = "";
            $options = array("id" => $save_id, "login_user_id" => $this->login_user->id);

            if ($this->request->getPost("reload_list")) {
                $view_data['comments'] = $this->Project_comments_model->get_details($options)->getResult();
                $response_data = $this->template->view("projects/comments/comment_list", $view_data);
            }
            echo json_encode(array("success" => true, "data" => $response_data, 'message' => app_lang('comment_submited')));

            $comment_info = $this->Project_comments_model->get_one($save_id);

            $notification_options = array("project_id" => $comment_info->project_id, "project_comment_id" => $save_id);

            if ($comment_info->file_id) { //file comment
                $notification_options["project_file_id"] = $comment_info->file_id;
                log_notification("project_file_commented", $notification_options);
            } else if ($comment_info->task_id) { //task comment
                $notification_options["task_id"] = $comment_info->task_id;
                log_notification("project_task_commented", $notification_options);
            } else if ($comment_info->customer_feedback_id) {  //customer feedback comment
                if ($comment_id) {
                    log_notification("project_customer_feedback_replied", $notification_options);
                } else {
                    log_notification("project_customer_feedback_added", $notification_options);
                }
            } else {  //project comment
                if ($comment_id) {
                    log_notification("project_comment_replied", $notification_options);
                } else {
                    log_notification("project_comment_added", $notification_options);
                }
            }
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
        }
    }

    function delete_comment($id = 0) {

        if (!$id) {
            exit();
        }

        $comment_info = $this->Project_comments_model->get_one($id);

        //only admin and creator can delete the comment
        if (!($this->login_user->is_admin || $comment_info->created_by == $this->login_user->id)) {
            app_redirect("forbidden");
        }


        //delete the comment and files
        if ($this->Project_comments_model->delete($id) && $comment_info->files) {

            //delete the files
            $file_path = get_setting("timeline_file_path");
            $files = unserialize($comment_info->files);

            foreach ($files as $file) {
                delete_app_files($file_path, array($file));
            }
        }
    }

    /* load all replies of a comment */

    function view_comment_replies($comment_id) {
        validate_numeric_value($comment_id);
        $view_data['reply_list'] = $this->Project_comments_model->get_details(array("comment_id" => $comment_id))->getResult();
        return $this->template->view("projects/comments/reply_list", $view_data);
    }

    /* show comment reply form */

    function comment_reply_form($comment_id, $type = "project", $type_id = 0) {
        validate_numeric_value($comment_id);
        validate_numeric_value($type_id);

        $view_data['comment_id'] = $comment_id;

        if ($type === "project") {
            $view_data['project_id'] = $type_id;
        } else if ($type === "task") {
            $view_data['task_id'] = $type_id;
        } else if ($type === "file") {
            $view_data['file_id'] = $type_id;
        } else if ($type == "customer_feedback") {
            $view_data['project_id'] = $type_id;
        }
        return $this->template->view("projects/comments/reply_form", $view_data);
    }

    /* load files view */

    function files($project_id) {
        validate_numeric_value($project_id);

        $this->init_project_permission_checker($project_id);

        if (!$this->can_view_files()) {
            app_redirect("forbidden");
        }

        $view_data['can_add_files'] = $this->can_add_files();
        $options = array("project_id" => $project_id);
        $view_data['files'] = $this->Project_files_model->get_details($options)->getResult();
        $view_data['project_id'] = $project_id;

        $file_categories = $this->File_category_model->get_details()->getResult();
        $file_categories_dropdown = array(array("id" => "", "text" => "- " . app_lang("category") . " -"));

        if ($file_categories) {
            foreach ($file_categories as $file_category) {
                $file_categories_dropdown[] = array("id" => $file_category->id, "text" => $file_category->name);
            }
        }

        $view_data["file_categories_dropdown"] = json_encode($file_categories_dropdown);

        $view_data["custom_field_headers"] = $this->Custom_fields_model->get_custom_field_headers_for_table("project_files", $this->login_user->is_admin, $this->login_user->user_type);
        $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("project_files", $this->login_user->is_admin, $this->login_user->user_type);

        return $this->template->view("projects/files/index", $view_data);
    }

    function view_file($file_id = 0) {
        validate_numeric_value($file_id);
        $file_info = $this->Project_files_model->get_details(array("id" => $file_id))->getRow();

        if ($file_info) {

            $this->init_project_permission_checker($file_info->project_id);

            if (!$this->can_view_files()) {
                app_redirect("forbidden");
            }

            $view_data['can_comment_on_files'] = $this->can_comment_on_files();

            $file_url = get_source_url_of_file(make_array_of_file($file_info), get_setting("project_file_path") . $file_info->project_id . "/");

            $view_data["file_url"] = $file_url;
            $view_data["is_image_file"] = is_image_file($file_info->file_name);
            $view_data["is_iframe_preview_available"] = is_iframe_preview_available($file_info->file_name);
            $view_data["is_google_preview_available"] = is_google_preview_available($file_info->file_name);
            $view_data["is_viewable_video_file"] = is_viewable_video_file($file_info->file_name);
            $view_data["is_google_drive_file"] = ($file_info->file_id && $file_info->service_type == "google") ? true : false;

            $view_data["file_info"] = $file_info;
            $options = array("file_id" => $file_id, "login_user_id" => $this->login_user->id);
            $view_data['comments'] = $this->Project_comments_model->get_details($options)->getResult();
            $view_data['file_id'] = $file_id;
            $view_data['project_id'] = $file_info->project_id;
            $view_data['current_url'] = get_uri("projects/view_file/" . $file_id);
            return $this->template->view("projects/files/view", $view_data);
        } else {
            show_404();
        }
    }

    /* file upload modal */

    function file_modal_form() {
        $view_data['model_info'] = $this->Project_files_model->get_one($this->request->getPost('id'));
        $project_id = $this->request->getPost('project_id') ? $this->request->getPost('project_id') : $view_data['model_info']->project_id;

        $view_data["custom_fields"] = $this->Custom_fields_model->get_combined_details("project_files", $view_data['model_info']->id, $this->login_user->is_admin, $this->login_user->user_type)->getResult();

        $this->init_project_permission_checker($project_id);

        if (!$this->can_add_files()) {
            app_redirect("forbidden");
        }

        $view_data['project_id'] = $project_id;

        $file_categories = $this->File_category_model->get_details()->getResult();
        $file_categories_dropdown = array("" => "-");

        if ($file_categories) {
            foreach ($file_categories as $file_category) {
                $file_categories_dropdown[$file_category->id] = $file_category->name;
            }
        }

        $view_data["file_categories_dropdown"] = $file_categories_dropdown;

        return $this->template->view('projects/files/modal_form', $view_data);
    }

    /* save project file data and move temp file to parmanent file directory */

    function save_file() {

        $project_id = $this->request->getPost('project_id');
        $category_id = $this->request->getPost('category_id');

        $this->init_project_permission_checker($project_id);

        if (!$this->can_add_files()) {
            app_redirect("forbidden");
        }

        $id = $this->request->getPost('id');

        $files = $this->request->getPost("files");
        $success = false;
        $now = get_current_utc_time();

        $target_path = getcwd() . "/" . get_setting("project_file_path") . $project_id . "/";

        if ($id) {
            $data = array(
                "description" => $this->request->getPost('description'),
                "category_id" => $category_id ? $category_id : 0
            );

            $success = $this->Project_files_model->ci_save($data, $id);
            save_custom_fields("project_files", $success, $this->login_user->is_admin, $this->login_user->user_type);
        } else {
            //process the fiiles which has been uploaded by dropzone
            if ($files && get_array_value($files, 0)) {
                foreach ($files as $file) {
                    $file_name = $this->request->getPost('file_name_' . $file);
                    $file_info = move_temp_file($file_name, $target_path, "");
                    if ($file_info) {
                        $data = array(
                            "project_id" => $project_id,
                            "file_name" => get_array_value($file_info, 'file_name'),
                            "file_id" => get_array_value($file_info, 'file_id'),
                            "service_type" => get_array_value($file_info, 'service_type'),
                            "description" => $this->request->getPost('description_' . $file),
                            "file_size" => $this->request->getPost('file_size_' . $file),
                            "created_at" => $now,
                            "uploaded_by" => $this->login_user->id,
                            "category_id" => $category_id ? $category_id : 0
                        );

                        $data = clean_data($data);

                        $success = $this->Project_files_model->ci_save($data);
                        save_custom_fields("project_files", $success, $this->login_user->is_admin, $this->login_user->user_type);
                        log_notification("project_file_added", array("project_id" => $project_id, "project_file_id" => $success));
                    } else {
                        $success = false;
                    }
                }
            }
            //process the files which has been submitted manually
            if ($_FILES) {
                $files = $_FILES['manualFiles'];
                if ($files && count($files) > 0) {
                    $description = $this->request->getPost('description');
                    foreach ($files["tmp_name"] as $key => $file) {
                        $temp_file = $file;
                        $file_name = $files["name"][$key];
                        $file_size = $files["size"][$key];

                        $file_info = move_temp_file($file_name, $target_path, "", $temp_file);
                        if ($file_info) {
                            $data = array(
                                "project_id" => $project_id,
                                "file_name" => get_array_value($file_info, 'file_name'),
                                "file_id" => get_array_value($file_info, 'file_id'),
                                "service_type" => get_array_value($file_info, 'service_type'),
                                "description" => get_array_value($description, $key),
                                "file_size" => $file_size,
                                "created_at" => $now,
                                "uploaded_by" => $this->login_user->id
                            );
                            $success = $this->Project_files_model->ci_save($data);
                            save_custom_fields("project_files", $success, $this->login_user->is_admin, $this->login_user->user_type);
                            log_notification("project_file_added", array("project_id" => $project_id, "project_file_id" => $success));
                        }
                    }
                }
            }
        }

        if ($success) {
            echo json_encode(array("success" => true, 'message' => app_lang('record_saved')));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
        }
    }

    /* upload a post file */

    function upload_file() {
        $options = array();
        if ($this->request->getGetPost("context") === "task_comment") {
            $options["allow_all_formats"] = true;
            $options["extra_formats"] = function_exists("get_task_comment_allowed_file_formats") ? get_task_comment_allowed_file_formats() : array();
            $options["max_bytes_callback"] = "get_task_comment_max_file_size";
        }
        upload_file_to_temp(false, $options);
    }

    /* check valid file for project */

    function validate_project_file() {
        $options = array();
        if ($this->request->getGetPost("context") === "task_comment") {
            $options["allow_all_formats"] = true;
            $options["extra_formats"] = function_exists("get_task_comment_allowed_file_formats") ? get_task_comment_allowed_file_formats() : array();
            $options["max_bytes_callback"] = "get_task_comment_max_file_size";
        }
        return validate_post_file($this->request->getPost("file_name"), (int) $this->request->getPost("file_size"), $options);
    }

    /* delete a file */

    function delete_file() {

        $id = $this->request->getPost('id');
        $info = $this->Project_files_model->get_one($id);

        $this->init_project_permission_checker($info->project_id);

        if (!$this->can_delete_files($info->uploaded_by)) {
            app_redirect("forbidden");
        }

        if ($this->Project_files_model->delete($id)) {

            //delete the files
            $file_path = get_setting("project_file_path");
            delete_app_files($file_path . $info->project_id . "/", array(make_array_of_file($info)));

            log_notification("project_file_deleted", array("project_id" => $info->project_id, "project_file_id" => $id));
            echo json_encode(array("success" => true, 'message' => app_lang('record_deleted')));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('record_cannot_be_deleted')));
        }
    }

    /* download a file */

    function download_file($id) {

        $file_info = $this->Project_files_model->get_one($id);

        $this->init_project_permission_checker($file_info->project_id);
        if (!$this->can_view_files()) {
            app_redirect("forbidden");
        }

        //serilize the path
        $file_data = serialize(array(array("file_name" => $file_info->project_id . "/" . $file_info->file_name, "file_id" => $file_info->file_id, "service_type" => $file_info->service_type)));

        //delete the file
        return $this->download_app_files(get_setting("project_file_path"), $file_data);
    }

    /* download multiple files as zip */

    function download_multiple_files($files_ids = "") {

        if ($files_ids) {


            $files_ids_array = explode('-', $files_ids);

            $files = $this->Project_files_model->get_files($files_ids_array);

            if ($files) {
                $file_path_array = array();
                $project_id = 0;

                foreach ($files->getResult() as $file_info) {

                    //we have to check the permission for each file
                    //initialize the permission check only if the project id is different

                    if ($project_id != $file_info->project_id) {
                        $this->init_project_permission_checker($file_info->project_id);
                        $project_id = $file_info->project_id;
                    }

                    if (!$this->can_view_files()) {
                        app_redirect("forbidden");
                    }

                    $file_path_array[] = array("file_name" => $file_info->project_id . "/" . $file_info->file_name, "file_id" => $file_info->file_id, "service_type" => $file_info->service_type);
                }

                $serialized_file_data = serialize($file_path_array);

                return $this->download_app_files(get_setting("project_file_path"), $serialized_file_data);
            }
        }
    }

    /* batch update modal form */

    function batch_update_modal_form($task_ids = "") {
        $this->access_only_team_members();
        $project_id = $this->request->getPost("project_id");

        if ($task_ids && $project_id) {
            $view_data = $this->_initialize_all_related_data_of_project($project_id);
            $view_data["task_ids"] = clean_data($task_ids);
            $view_data["project_id"] = $project_id;

            return $this->template->view("projects/tasks/batch_update/modal_form", $view_data);
        } else {
            show_404();
        }
    }

    /* save batch tasks */

    function save_batch_update() {
        $this->access_only_team_members();

        $this->validate_submitted_data(array(
            "project_id" => "required|numeric"
        ));

        $project_id = $this->request->getPost('project_id');
        $this->init_project_permission_checker($project_id);

        if (!$this->can_edit_tasks()) {
            app_redirect("forbidden");
        }

        $batch_fields = $this->request->getPost("batch_fields");
        if ($batch_fields) {
            $fields_array = explode('-', $batch_fields);

            $data = array();
            foreach ($fields_array as $field) {
                if ($field != "project_id") {
                    $data[$field] = $this->request->getPost($field);
                }
            }

            $data = clean_data($data);

            $task_ids = $this->request->getPost("task_ids");
            if ($task_ids) {
                $tasks_ids_array = explode('-', $task_ids);
                $now = get_current_utc_time();
                $in_review_status_id = function_exists('get_in_review_task_status_id') ? (int) get_in_review_task_status_id() : 0;
                $done_status_id = function_exists('get_done_task_status_id') ? (int) get_done_task_status_id() : 0;
                $changes_status_id = function_exists('get_changes_task_status_id') ? (int) get_changes_task_status_id() : 0;

                if (array_key_exists("status_id", $data)) {
                    $target_status_id = (int) get_array_value($data, "status_id");
                    foreach ($tasks_ids_array as $check_id) {
                        $check_task = $this->Tasks_model->get_one($check_id);
                        $status_err = $this->_validate_task_status_transition($check_task, $target_status_id);
                        if ($status_err !== "") {
                            echo json_encode(array("success" => false, 'message' => $status_err));
                            return false;
                        }
                    }
                }

                $stopped_timers_total = 0;

                foreach ($tasks_ids_array as $id) {
                    $task_data = $data;
                    unset($task_data["activity_log_id"]);
                    unset($task_data["status_changed_at"]);

                    //check user's permission on this task's project
                    $task_info = $this->Tasks_model->get_one($id);
                    $this->init_project_permission_checker($task_info->project_id);
                    if (!$this->can_edit_tasks()) {
                        app_redirect("forbidden");
                    }

                    $old_status_id = (int) $task_info->status_id;
                    $target_status_id = array_key_exists("status_id", $task_data) ? (int) get_array_value($task_data, "status_id") : $old_status_id;

                    if (array_key_exists("status_id", $task_data)) {
                        if ($old_status_id !== $target_status_id) {
                            $task_data["status_changed_at"] = $now;
                            if (function_exists('apply_review_stamp_on_status_change')) {
                                apply_review_stamp_on_status_change($task_info, $target_status_id, $task_data, $now);
                            }
                            if (function_exists('apply_task_points_review_rules_on_status_change')) {
                                apply_task_points_review_rules_on_status_change($task_info, $target_status_id, $task_data, $now);
                            }
                        }
                    }

                    $task_save_data = $task_data;
                    if (array_key_exists("points", $task_save_data) && function_exists("task_points_second_edit_blocked") && task_points_second_edit_blocked($task_info, $task_save_data["points"])) {
                        unset($task_save_data["points"]);
                    } else if (array_key_exists("points", $task_save_data) && (float) $task_info->points !== (float) $task_save_data["points"]) {
                        $task_save_data["points_edited"] = 1;
                    }

                    $save_id = $this->Tasks_model->ci_save($task_save_data, $id);

                    if ($save_id) {
                        if (array_key_exists("status_id", $task_data) && $old_status_id !== $target_status_id) {
                            $stopped_timers_total += $this->_stop_user_timers_if_moved_to_review($save_id, $old_status_id, $target_status_id, $now);
                        }
                        //we don't send notification if the task is changing on the same position
                        $activity_log_id = get_array_value($task_save_data, "activity_log_id");
                        if ($activity_log_id) {
                            log_notification("project_task_updated", array("project_id" => $project_id, "task_id" => $save_id, "activity_log_id" => $activity_log_id));
                        }
                    }
                }

                $response = array("success" => true, 'message' => app_lang('record_saved'));
                if ($stopped_timers_total > 0) {
                    $response["timer_stopped_for_review"] = true;
                    $response["timer_stopped_message"] = app_lang("timer_stopped_because_sent_for_review");
                }
                echo json_encode($response);
            }
        } else {
            echo json_encode(array('success' => false, 'message' => app_lang('no_field_has_selected')));
            return false;
        }
    }

    /* download files by zip */

    function download_comment_files($id) {

        $info = $this->Project_comments_model->get_one($id);

        $this->init_project_permission_checker($info->project_id);
        if ($this->login_user->user_type == "client" && !$this->is_clients_project) {

            app_redirect("forbidden");
        } else if ($this->login_user->user_type == "user" && !$this->can_view_tasks()) {
            app_redirect("forbidden");
        }

        return $this->download_app_files(get_setting("timeline_file_path"), $info->files);
    }

    /* list of files, prepared for datatable  */

    function files_list_data($project_id = 0) {
        validate_numeric_value($project_id);
        $this->init_project_permission_checker($project_id);

        if (!$this->can_view_files()) {
            app_redirect("forbidden");
        }

        $custom_fields = $this->Custom_fields_model->get_available_fields_for_table("project_files", $this->login_user->is_admin, $this->login_user->user_type);

        $options = array(
            "project_id" => $project_id,
            "category_id" => $this->request->getPost("category_id"),
            "custom_fields" => $custom_fields,
            "custom_field_filter" => $this->prepare_custom_field_filter_values("project_files", $this->login_user->is_admin, $this->login_user->user_type)
        );

        $list_data = $this->Project_files_model->get_details($options)->getResult();
        $result = array();
        foreach ($list_data as $data) {
            $result[] = $this->_make_file_row($data, $custom_fields);
        }
        echo json_encode(array("data" => $result));
    }

    /* prepare a row of file list table */

    private function _make_file_row($data, $custom_fields) {
        $file_icon = get_file_icon(strtolower(pathinfo($data->file_name, PATHINFO_EXTENSION)));

        $image_url = get_avatar($data->uploaded_by_user_image);
        $uploaded_by = "<span class='avatar avatar-xs mr10'><img src='$image_url' alt='...'></span> $data->uploaded_by_user_name";

        if ($data->uploaded_by_user_type == "staff") {
            $uploaded_by = get_team_member_profile_link($data->uploaded_by, $uploaded_by);
        } else {
            $uploaded_by = get_client_contact_profile_link($data->uploaded_by, $uploaded_by);
        }

        $description = "<div class='float-start text-wrap'>" .
                js_anchor(remove_file_prefix($data->file_name), array('title' => "", "data-toggle" => "app-modal", "data-sidebar" => "1", "data-url" => get_uri("projects/view_file/" . $data->id)));

        if ($data->description) {
            $description .= "<br /><span class='text-wrap'>" . $data->description . "</span></div>";
        } else {
            $description .= "</div>";
        }

        //show checkmark to download multiple files
        $checkmark = js_anchor("<span class='checkbox-blank mr15 float-start'></span>", array('title' => "", "class" => "", "data-id" => $data->id, "data-act" => "download-multiple-file-checkbox")) . $data->id;

        $row_data = array(
            $checkmark,
            "<div data-feather='$file_icon' class='mr10 float-start'></div>" . $description,
            $data->category_name ? $data->category_name : "-",
            convert_file_size($data->file_size),
            $uploaded_by,
            format_to_datetime($data->created_at)
        );

        foreach ($custom_fields as $field) {
            $cf_id = "cfv_" . $field->id;
            $row_data[] = $this->template->view("custom_fields/output_" . $field->field_type, array("value" => $data->$cf_id));
        }

        $options = anchor(get_uri("projects/download_file/" . $data->id), "<i data-feather='download-cloud' class='icon-16'></i>", array("title" => app_lang("download")));
        if ($this->can_add_files()) {
            $options .= modal_anchor(get_uri("projects/file_modal_form"), "<i data-feather='edit' class='icon-16'></i>", array("class" => "edit", "title" => app_lang('edit_files'), "data-post-id" => $data->id));
        }
        if ($this->can_delete_files($data->uploaded_by)) {
            $options .= js_anchor("<i data-feather='x' class='icon-16'></i>", array('title' => app_lang('delete_file'), "class" => "delete", "data-id" => $data->id, "data-action-url" => get_uri("projects/delete_file"), "data-action" => "delete-confirmation"));
        }

        $row_data[] = $options;

        return $row_data;
    }

    /* load notes view */

    function notes($project_id) {
        validate_numeric_value($project_id);
        $this->access_only_team_members();
        $view_data['project_id'] = $project_id;
        return $this->template->view("projects/notes/index", $view_data);
    }

    /* load history view */

    function history($offset = 0, $log_for = "", $log_for_id = "", $log_type = "", $log_type_id = "") {
        if ($this->login_user->user_type !== "staff" && ($this->login_user->user_type == "client" && get_setting("client_can_view_activity") !== "1")) {
            app_redirect("forbidden");
        }

        $view_data['offset'] = $offset;
        $view_data['activity_logs_params'] = array("log_for" => $log_for, "log_for_id" => $log_for_id, "log_type" => $log_type, "log_type_id" => $log_type_id, "limit" => 20, "offset" => $offset);
        return $this->template->view("projects/history/index", $view_data);
    }

    /* load project members view */

    function members($project_id = 0) {
        validate_numeric_value($project_id);
        $this->access_only_team_members();
        $view_data['project_id'] = $project_id;
        return $this->template->view("projects/project_members/index", $view_data);
    }

    /* load payments tab  */

    function payments($project_id) {
        validate_numeric_value($project_id);
        $this->access_only_team_members();
        if ($project_id) {
            $view_data['project_info'] = $this->Projects_model->get_details(array("id" => $project_id))->getRow();
            $view_data['project_id'] = $project_id;
            return $this->template->view("projects/payments/index", $view_data);
        }
    }

    /* load invoices tab  */

    function invoices($project_id, $client_id = 0) {
        $this->access_only_team_members_or_client_contact($client_id);
        validate_numeric_value($project_id);
        if ($project_id) {
            $view_data['project_id'] = $project_id;
            $view_data['project_info'] = $this->Projects_model->get_details(array("id" => $project_id))->getRow();

            $view_data["custom_field_headers"] = $this->Custom_fields_model->get_custom_field_headers_for_table("invoices", $this->login_user->is_admin, $this->login_user->user_type);
            $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("invoices", $this->login_user->is_admin, $this->login_user->user_type);

            $view_data["can_edit_invoices"] = $this->can_edit_invoices();

            return $this->template->view("projects/invoices/index", $view_data);
        }
    }

    /* load expenses tab  */

    function expenses($project_id) {
        validate_numeric_value($project_id);
        $this->access_only_team_members();
        if ($project_id) {
            $view_data['project_id'] = $project_id;

            $view_data["custom_field_headers"] = $this->Custom_fields_model->get_custom_field_headers_for_table("expenses", $this->login_user->is_admin, $this->login_user->user_type);
            $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("expenses", $this->login_user->is_admin, $this->login_user->user_type);

            return $this->template->view("projects/expenses/index", $view_data);
        }
    }

    //save project status
    function change_status($project_id, $status) {
        if ($project_id && $this->can_create_projects() && ($status == "completed" || $status == "hold" || $status == "canceled" || $status == "open" )) {
            validate_numeric_value($project_id);
            $status_data = array("status" => $status);
            $save_id = $this->Projects_model->ci_save($status_data, $project_id);

            //send notification
            if ($status == "completed") {
                log_notification("project_completed", array("project_id" => $save_id));
            }
        }
    }

    //load gantt tab
    function gantt($project_id = 0) {

        if ($project_id) {
            validate_numeric_value($project_id);
            $this->init_project_permission_checker($project_id);

            if (!$this->can_view_gantt()) {
                app_redirect("forbidden");
            }

            $view_data['project_id'] = $project_id;

            //prepare members list
            $view_data['milestone_dropdown'] = $this->_get_milestones_dropdown_list($project_id);
            $view_data['project_members_dropdown'] = $this->_get_project_members_dropdown_list($project_id);
            $view_data["show_milestone_info"] = $this->can_view_milestones();

            $view_data['show_project_members_dropdown'] = true;
            if ($this->login_user->user_type == "client") {
                $view_data['show_project_members_dropdown'] = false;
            }

            $exclude_status_ids = $this->get_removed_task_status_ids($project_id);
            $statuses = $this->Task_status_model->get_details(array("exclude_status_ids" => $exclude_status_ids))->getResult();

            $status_dropdown = array();

            foreach ($statuses as $status) {
                $status_dropdown[] = array("id" => $status->id, "text" => ( $status->key_name ? app_lang($status->key_name) : $status->title));
            }

            $view_data['status_dropdown'] = json_encode($status_dropdown);

            return $this->template->view("projects/gantt/index", $view_data);
        }
    }

    //prepare gantt data for gantt chart
    function gantt_data($project_id = 0, $group_by = "milestones", $milestone_id = 0, $user_id = 0, $status = "") {
        validate_numeric_value($project_id);
        validate_numeric_value($milestone_id);
        validate_numeric_value($user_id);
        $can_edit_tasks = true;
        if ($project_id) {
            $this->init_project_permission_checker($project_id);
            if (!$this->can_view_gantt()) {
                app_redirect("forbidden");
            }

            if (!$this->can_edit_tasks()) {
                $can_edit_tasks = false;
            }
        }

        $options = array(
            "status_ids" => str_replace('-', ',', $status),
            "show_assigned_tasks_only_user_id" => $this->show_assigned_tasks_only_user_id(),
            "milestone_id" => $milestone_id,
            "assigned_to" => $user_id
        );

        if (!$status) {
            $options["exclude_status"] = 3; //don't show completed tasks by default
        }

        $options["project_id"] = $project_id;

        if ($this->login_user->user_type == "staff" && !$this->can_manage_all_projects()) {
            $options["user_id"] = $this->login_user->id;
        }

        $gantt_data = $this->Projects_model->get_gantt_data($options);
        $now = get_current_utc_time("Y-m-d");

        $tasks_array = array();
        $group_array = array();

        foreach ($gantt_data as $data) {

            $start_date = is_date_exists($data->start_date) ? $data->start_date : $now;
            $end_date = is_date_exists($data->end_date) ? $data->end_date : $data->milestone_due_date;

            if (!is_date_exists($end_date)) {
                $end_date = $start_date;
            }

            $group_id = 0;
            $group_name = "";

            if ($group_by === "milestones") {
                $group_id = $data->milestone_id;
                $group_name = $data->milestone_title;
            } else if ($group_by === "members") {
                $group_id = $data->assigned_to;
                $group_name = $data->assigned_to_name;
            } else if ($group_by === "projects") {
                $group_id = $data->project_id;
                $group_name = $data->project_name;
            }

            //prepare final group credentials
            $group_id = $group_by . "-" . $group_id;
            if (!$group_name) {
                $group_name = app_lang("not_specified");
            }

            $color = $data->status_color;

            //has deadline? change the color of date based on status
            if ($data->status_id == "1" && is_date_exists($data->end_date) && get_my_local_time("Y-m-d") > $data->end_date) {
                $color = "#d9534f";
            }

            if ($end_date < $start_date) {
                $end_date = $start_date;
            }

            //don't add any tasks if more than 5 years before of after
            if ($this->invalid_date_of_gantt($start_date, $end_date)) {
                continue;
            }

            if (!in_array($group_id, array_column($group_array, "id"))) {
                //it's a group and not added, add it first
                $gantt_array_data = array(
                    "id" => $group_id,
                    "name" => $group_name,
                    "start" => $start_date,
                    "end" => add_period_to_date($start_date, 3, "days"),
                    "draggable" => false, //disable group dragging
                    "custom_class" => "no-drag",
                    "progress" => 0 //we've to add this to prevent error
                );

                //add group seperately 
                $group_array[] = $gantt_array_data;
            }

            //so, the group is already added
            //prepare group start date
            //get the first start date from tasks
            $group_key = array_search($group_id, array_column($group_array, "id"));
            if (get_array_value($group_array[$group_key], "start") > $start_date) {
                $group_array[$group_key]["start"] = $start_date;
                $group_array[$group_key]["end"] = add_period_to_date($start_date, 3, "days");
            }

            $dependencies = $group_id;

            //link parent task
            if ($data->parent_task_id) {
                $dependencies .= ", " . $data->parent_task_id;
            }

            //add task data under a group
            $gantt_array_data = array(
                "id" => $data->task_id,
                "name" => $data->task_title,
                "start" => $start_date,
                "end" => $end_date,
                "bg_color" => $color,
                "progress" => 0, //we've to add this to prevent error
                "dependencies" => $dependencies,
                "draggable" => $can_edit_tasks ? true : false, //disable dragging for non-permitted users
            );

            $tasks_array[$group_id][] = $gantt_array_data;
        }

        $gantt = array();

        //prepare final gantt data
        foreach ($tasks_array as $key => $tasks) {
            //add group first
            $gantt[] = get_array_value($group_array, array_search($key, array_column($group_array, "id")));

            //add tasks
            foreach ($tasks as $task) {
                $gantt[] = $task;
            }
        }

        echo json_encode($gantt);
    }

    private function invalid_date_of_gantt($start_date, $end_date) {
        $start_year = explode('-', $start_date);
        $start_year = get_array_value($start_year, 0);

        $end_year = explode('-', $end_date);
        $end_year = get_array_value($end_year, 0);

        $current_year = get_today_date();
        $current_year = explode('-', $current_year);
        $current_year = get_array_value($current_year, 0);

        if (($current_year - $start_year) > 5 || ($start_year - $current_year) > 5 || ($current_year - $end_year) > 5 || ($end_year - $current_year) > 5) {
            return true;
        }
    }

    /* load project settings modal */

    function settings_modal_form() {
        $project_id = $this->request->getPost('project_id');

        $can_edit_timesheet_settings = $this->can_edit_timesheet_settings($project_id);
        $can_edit_slack_settings = $this->can_edit_slack_settings();
        $can_create_projects = $this->can_create_projects();

        if (!$project_id || !($can_edit_timesheet_settings || $can_edit_slack_settings || $can_create_projects)) {
            app_redirect("forbidden");
        }


        $this->init_project_settings($project_id);

        $view_data['project_id'] = $project_id;
        $view_data['can_edit_timesheet_settings'] = $can_edit_timesheet_settings;
        $view_data['can_edit_slack_settings'] = $can_edit_slack_settings;
        $view_data["can_create_projects"] = $this->can_create_projects();

        $task_statuses_dropdown = array();
        $task_statuses = $this->Task_status_model->get_details()->getResult();
        foreach ($task_statuses as $task_status) {
            $task_statuses_dropdown[] = array("id" => $task_status->id, "text" => $task_status->key_name ? app_lang($task_status->key_name) : $task_status->title);
        }

        $view_data["task_statuses_dropdown"] = json_encode($task_statuses_dropdown);
        $view_data["project_info"] = $this->Projects_model->get_one($project_id);

        return $this->template->view('projects/settings/modal_form', $view_data);
    }

    /* save project settings */

    function save_settings() {
        $project_id = $this->request->getPost('project_id');

        $can_edit_timesheet_settings = $this->can_edit_timesheet_settings($project_id);
        $can_edit_slack_settings = $this->can_edit_slack_settings();
        $can_create_projects = $this->can_create_projects();

        if (!$project_id || !($can_edit_timesheet_settings || $can_edit_slack_settings || $can_create_projects)) {
            app_redirect("forbidden");
        }

        $this->validate_submitted_data(array(
            "project_id" => "required|numeric"
        ));

        $settings = array();
        if ($can_edit_timesheet_settings) {
            $settings[] = "client_can_view_timesheet";
        }

        if ($can_edit_slack_settings) {
            $settings[] = "project_enable_slack";
            $settings[] = "project_slack_webhook_url";
        }

        if ($can_create_projects) {
            $settings[] = "remove_task_statuses";
        }

        foreach ($settings as $setting) {
            $value = $this->request->getPost($setting);
            if (!$value) {
                $value = "";
            }

            $this->Project_settings_model->save_setting($project_id, $setting, $value);
        }

        //send test message
        if ($can_edit_slack_settings && $this->request->getPost("send_a_test_message")) {
            helper('notifications');
            if (send_slack_notification("test_slack_notification", $this->login_user->id, 0, $this->request->getPost("project_slack_webhook_url"))) {
                echo json_encode(array("success" => true, 'message' => app_lang('settings_updated')));
            } else {
                echo json_encode(array("success" => false, 'message' => app_lang('slack_notification_error_message')));
            }
        } else {
            echo json_encode(array("success" => true, 'message' => app_lang('settings_updated')));
        }
    }

    /* checklist */

    function save_checklist_item() {

        $task_id = $this->request->getPost("task_id");
        $is_checklist_group = $this->request->getPost("is_checklist_group");

        $this->validate_submitted_data(array(
            "task_id" => "required|numeric"
        ));

        $project_id = $this->Tasks_model->get_one($task_id)->project_id;

        $this->init_project_permission_checker($project_id);

        if ($task_id) {
            if (!$this->can_edit_tasks()) {
                app_redirect("forbidden");
            }
        }

        $success_data = "";
        if ($is_checklist_group) {
            $checklist_group_id = $this->request->getPost("checklist-add-item");
            $checklists = $this->Checklist_template_model->get_details(array("group_id" => $checklist_group_id))->getResult();
            foreach ($checklists as $checklist) {
                $data = array(
                    "task_id" => $task_id,
                    "title" => $checklist->title
                );
                $save_id = $this->Checklist_items_model->ci_save($data);
                if ($save_id) {
                    $item_info = $this->Checklist_items_model->get_one($save_id);
                    $success_data .= $this->_make_checklist_item_row($item_info);
                }
            }
        } else {
            $data = array(
                "task_id" => $task_id,
                "title" => $this->request->getPost("checklist-add-item")
            );
            $save_id = $this->Checklist_items_model->ci_save($data);
            if ($save_id) {
                $item_info = $this->Checklist_items_model->get_one($save_id);
                $success_data = $this->_make_checklist_item_row($item_info);
            }
        }

        if ($success_data) {
            echo json_encode(array("success" => true, "data" => $success_data, 'id' => $save_id));
        } else {
            echo json_encode(array("success" => false));
        }
    }

    private function _make_checklist_item_row($data = array(), $return_type = "row") {
        $checkbox_class = "checkbox-blank";
        $title_class = "";
        $is_checked_value = 1;
        $title_value = link_it($data->title);

        if ($data->is_checked == 1) {
            $is_checked_value = 0;
            $checkbox_class = "checkbox-checked";
            $title_class = "text-line-through text-off";
            $title_value = $data->title;
        }

        $status = js_anchor("<span class='$checkbox_class mr15 float-start'></span>", array('title' => "", "data-id" => $data->id, "data-value" => $is_checked_value, "data-act" => "update-checklist-item-status-checkbox"));
        if (!$this->can_edit_tasks()) {
            $status = "";
        }

        $title = "<span class='font-13 $title_class'>" . $title_value . "</span>";

        $delete = ajax_anchor(get_uri("projects/delete_checklist_item/$data->id"), "<div class='float-end'><i data-feather='x' class='icon-16'></i></div>", array("class" => "delete-checklist-item", "title" => app_lang("delete_checklist_item"), "data-fade-out-on-success" => "#checklist-item-row-$data->id"));
        if (!$this->can_edit_tasks()) {
            $delete = "";
        }

        if ($return_type == "data") {
            return $status . $delete . $title;
        }

        return "<div id='checklist-item-row-$data->id' class='list-group-item mb5 checklist-item-row b-a rounded text-break' data-id='$data->id'>" . $status . $delete . $title . "</div>";
    }

    function save_checklist_item_status($id = 0) {
        $task_id = $this->Checklist_items_model->get_one($id)->task_id;
        $project_id = $this->Tasks_model->get_one($task_id)->project_id;

        $this->init_project_permission_checker($project_id);

        if (!$this->can_edit_tasks()) {
            app_redirect("forbidden");
        }

        $data = array(
            "is_checked" => $this->request->getPost('value')
        );

        $save_id = $this->Checklist_items_model->ci_save($data, $id);

        if ($save_id) {
            $item_info = $this->Checklist_items_model->get_one($save_id);
            echo json_encode(array("success" => true, "data" => $this->_make_checklist_item_row($item_info, "data"), 'id' => $save_id));
        } else {
            echo json_encode(array("success" => false));
        }
    }

    function save_checklist_items_sort() {
        $sort_values = $this->request->getPost("sort_values");
        if ($sort_values) {
            //extract the values from the comma separated string
            $sort_array = explode(",", $sort_values);

            $task_id = 0;
            foreach ($sort_array as $value) {
                $sort_item = explode("-", $value); //extract id and sort value
                $id = get_array_value($sort_item, 0);
                validate_numeric_value($id);

                $checklist_item = $this->Checklist_items_model->get_one($id);
                if (!$checklist_item || empty($checklist_item->id)) {
                    app_redirect("forbidden");
                }

                if (!$task_id) {
                    $task_id = (int) $checklist_item->task_id;
                    $task_info = $this->Tasks_model->get_one($task_id);
                    if (!$task_info || empty($task_info->id)) {
                        app_redirect("forbidden");
                    }
                    $this->init_project_permission_checker($task_info->project_id);
                    if (!$this->can_edit_tasks()) {
                        app_redirect("forbidden");
                    }
                } else if ((int) $checklist_item->task_id !== $task_id) {
                    app_redirect("forbidden");
                }
            }

            //update the value in db
            foreach ($sort_array as $value) {
                $sort_item = explode("-", $value); //extract id and sort value

                $id = get_array_value($sort_item, 0);
                $sort = get_array_value($sort_item, 1);

                validate_numeric_value($id);

                $data = array("sort" => is_numeric($sort) ? (int) $sort : 0);
                $this->Checklist_items_model->ci_save($data, $id);
            }
        }
    }

    function delete_checklist_item($id) {

        $task_id = $this->Checklist_items_model->get_one($id)->task_id;
        $project_id = $this->Tasks_model->get_one($task_id)->project_id;

        $this->init_project_permission_checker($project_id);

        if ($id) {
            if (!$this->can_edit_tasks()) {
                app_redirect("forbidden");
            }
        }

        if ($this->Checklist_items_model->delete($id)) {
            echo json_encode(array("success" => true));
        } else {
            echo json_encode(array("success" => false));
        }
    }

    /* get member suggestion with start typing '@' */

    function get_member_suggestion_to_mention() {

        $this->validate_submitted_data(array(
            "project_id" => "required|numeric"
        ));

        $project_id = $this->request->getPost("project_id");

        $project_members = $this->Project_members_model->get_project_members_dropdown_list($project_id, "", $this->can_access_clients())->getResult();
        $project_members_dropdown = array();
        foreach ($project_members as $member) {
            $project_members_dropdown[] = array("name" => $member->member_name, "content" => "@[" . $member->member_name . " :" . $member->user_id . "]");
        }

        if ($project_members_dropdown) {
            echo json_encode(array("success" => TRUE, "data" => $project_members_dropdown));
        } else {
            echo json_encode(array("success" => FALSE));
        }
    }

    //reset projects dropdown on changing of client 
    function get_projects_of_selected_client_for_filter() {
        $this->access_only_team_members();
        $client_id = $this->request->getPost("client_id");
        if ($client_id) {
            $projects = $this->Projects_model->get_all_where(array("client_id" => $client_id, "deleted" => 0), 0, 0, "title")->getResult();
            $projects_dropdown = array(array("id" => "", "text" => "- " . app_lang("project") . " -"));
            foreach ($projects as $project) {
                $projects_dropdown[] = array("id" => $project->id, "text" => $project->title);
            }
            echo json_encode($projects_dropdown);
        } else {
            //we have show all projects by de-selecting client
            echo json_encode($this->_get_all_projects_dropdown_list());
        }
    }

    //get clients dropdown
    private function _get_clients_dropdown() {
        $clients_dropdown = array(array("id" => "", "text" => "- " . app_lang("client") . " -"));
        $clients = $this->Clients_model->get_dropdown_list(array("company_name"), "id", array("is_lead" => 0));
        foreach ($clients as $key => $value) {
            $clients_dropdown[] = array("id" => $key, "text" => $value);
        }
        return $clients_dropdown;
    }

    //show timesheets chart
    function timesheet_chart($project_id = 0) {
        validate_numeric_value($project_id);
        $members = $this->_get_members_to_manage_timesheet();

        $view_data['members_dropdown'] = json_encode($this->_prepare_members_dropdown_for_timesheet_filter($members));
        $view_data['projects_dropdown'] = json_encode($this->_get_all_projects_dropdown_list_for_timesheets_filter());
        $view_data["project_id"] = $project_id;

        return $this->template->view("projects/timesheets/timesheet_chart", $view_data);
    }

    //load global gantt view
    function all_gantt() {
        $this->access_only_team_members();

        //only admin/ the user has permission to manage all projects, can see all projects, other team mebers can see only their own projects.
        $options = array("status" => "open");
        if (!$this->can_manage_all_projects()) {
            $options["user_id"] = $this->login_user->id;
        }

        $projects = $this->Projects_model->get_details($options)->getResult();

        if ($projects) {
            $this->init_project_permission_checker(get_array_value($projects, 0)->id);
            if (!$this->can_view_gantt()) {
                app_redirect("forbidden");
            }
        }

        //get projects dropdown
        $projects_dropdown = array(array("id" => "", "text" => "- " . app_lang("project") . " -"));
        foreach ($projects as $project) {
            $projects_dropdown[] = array("id" => $project->id, "text" => $project->title);
        }

        $view_data['projects_dropdown'] = json_encode($projects_dropdown);

        $project_id = 0;
        $view_data['project_id'] = $project_id;

        //prepare members list
        $view_data['milestone_dropdown'] = $this->_get_milestones_dropdown_list($project_id);
        $view_data["show_milestone_info"] = $this->can_view_milestones();

        $team_members_dropdown = array(array("id" => "", "text" => "- " . app_lang("assigned_to") . " -"));
        $assigned_to_list = $this->Users_model->get_dropdown_list(array("first_name", "last_name"), "id", array("deleted" => 0, "user_type" => "staff"));
        foreach ($assigned_to_list as $key => $value) {
            $team_members_dropdown[] = array("id" => $key, "text" => $value);
        }

        $view_data['project_members_dropdown'] = json_encode($team_members_dropdown);

        $view_data['show_project_members_dropdown'] = true;
        if ($this->login_user->user_type == "client") {
            $view_data['show_project_members_dropdown'] = false;
        }

        $exclude_status_ids = $this->get_removed_task_status_ids($project_id);
        $statuses = $this->Task_status_model->get_details(array("exclude_status_ids" => $exclude_status_ids))->getResult();

        $status_dropdown = array();

        foreach ($statuses as $status) {
            $status_dropdown[] = array("id" => $status->id, "text" => ( $status->key_name ? app_lang($status->key_name) : $status->title));
        }

        $view_data['status_dropdown'] = json_encode($status_dropdown);
        $view_data['show_tasks_tab'] = true;

        return $this->template->rander("projects/gantt/index", $view_data);
    }

    //timesheets chart data
    function timesheet_chart_data($project_id = 0) {
        if (!$project_id) {
            $project_id = $this->request->getPost("project_id");
        }

        validate_numeric_value($project_id);

        $this->init_project_permission_checker($project_id);
        $this->init_project_settings($project_id); //since we'll check this permission project wise

        if (!$this->can_view_timesheet($project_id, true)) {
            app_redirect("forbidden");
        }

        $timesheets = array();
        $timesheets_array = array();
        $ticks = array();

        $start_date = $this->request->getPost("start_date");
        $end_date = $this->request->getPost("end_date");
        $user_id = $this->request->getPost("user_id");

        $options = array(
            "start_date" => $start_date,
            "end_date" => $end_date,
            "user_id" => $user_id,
            "project_id" => $project_id
        );

        //get allowed member ids
        $members = $this->_get_members_to_manage_timesheet();
        if ($members != "all" && $this->login_user->user_type == "staff") {
            //if user has permission to access all members, query param is not required
            //client can view all timesheet
            $options["allowed_members"] = $members;
        }

        $timesheets_result = $this->Timesheets_model->get_timesheet_statistics($options)->timesheets_data;
        $timesheet_users_result = $this->Timesheets_model->get_timesheet_statistics($options)->timesheet_users_data;

        $user_result = array();
        foreach ($timesheet_users_result AS $user) {
            $time = convert_seconds_to_time_format($user->total_sec);
            $user_result[] = "<div class='user-avatar avatar-30 avatar-circle' data-bs-toggle='tooltip' title='" . $user->user_name . " - " . $time . "'><img alt='' src='" . get_avatar($user->user_avatar) . "'></div>";
        }

        $days_of_month = date("t", strtotime($start_date));

        for ($i = 1; $i <= $days_of_month; $i++) {
            $timesheets[$i] = 0;
        }

        foreach ($timesheets_result as $value) {
            $timesheets[$value->day * 1] = $value->total_sec / 60 / 60;
        }

        foreach ($timesheets as $value) {
            $timesheets_array[] = $value;
        }

        for ($i = 1; $i <= $days_of_month; $i++) {
            $ticks[] = $i;
        }

        echo json_encode(array("timesheets" => $timesheets_array, "ticks" => $ticks, "timesheet_users_result" => $user_result));
    }

    function save_dependency_tasks() {
        $task_id = $this->request->getPost("task_id");
        if ($task_id) {
            $dependency_task = $this->request->getPost("dependency_task");
            $dependency_type = $this->request->getPost("dependency_type");

            if ($dependency_task) {
                //add the new task with old
                $task_info = $this->Tasks_model->get_one($task_id);
                $this->init_project_permission_checker($task_info->project_id);
                if (!$this->can_edit_tasks()) {
                    app_redirect("forbidden");
                }

                $dependency_tasks = $task_info->$dependency_type;
                if ($dependency_tasks) {
                    $dependency_tasks .= "," . $dependency_task;
                } else {
                    $dependency_tasks = $dependency_task;
                }

                $data = array(
                    $dependency_type => $dependency_tasks
                );

                $data = clean_data($data);

                $this->Tasks_model->update_custom_data($data, $task_id);
                $dependency_task_info = $this->Tasks_model->get_details(array("id" => $dependency_task))->getRow();

                echo json_encode(array("success" => true, "data" => $this->_make_dependency_tasks_row_data($dependency_task_info, $task_id, $dependency_type), 'message' => app_lang('record_saved')));
            }
        }
    }

    private function _get_all_dependency_for_this_task($task_id) {
        $task_info = $this->Tasks_model->get_one($task_id);
        $blocked_by = $this->_get_all_dependency_for_this_task_specific($task_info->blocked_by, $task_id, "blocked_by");
        $blocking = $this->_get_all_dependency_for_this_task_specific($task_info->blocking, $task_id, "blocking");

        $all_tasks = $blocked_by;
        if ($blocking) {
            if ($all_tasks) {
                $all_tasks .= "," . $blocking;
            } else {
                $all_tasks = $blocking;
            }
        }

        return $all_tasks;
    }

    function get_existing_dependency_tasks($task_id = 0) {
        if ($task_id) {
            validate_numeric_value($task_id);
            $model_info = $this->Tasks_model->get_details(array("id" => $task_id))->getRow();

            $this->init_project_permission_checker($model_info->project_id);

            if (!$this->can_view_tasks($model_info->project_id, $task_id)) {
                app_redirect("forbidden");
            }

            $all_dependency_tasks = $this->_get_all_dependency_for_this_task($task_id);

            //add this task id
            if ($all_dependency_tasks) {
                $all_dependency_tasks .= "," . $task_id;
            } else {
                $all_dependency_tasks = $task_id;
            }

            //make tasks dropdown
            $tasks_dropdown = array();
            $tasks = $this->Tasks_model->get_details(array("project_id" => $model_info->project_id, "exclude_task_ids" => $all_dependency_tasks))->getResult();
            foreach ($tasks as $task) {
                $tasks_dropdown[] = array("id" => $task->id, "text" => $task->id . " - " . $task->title);
            }

            echo json_encode(array("success" => true, "tasks_dropdown" => $tasks_dropdown));
        }
    }

    private function _get_all_dependency_for_this_task_specific($task_ids = "", $task_id = 0, $type = "") {
        if ($task_id && $type) {
            //find the other tasks dependency with this task
            $dependency_tasks = $this->Tasks_model->get_all_dependency_for_this_task($task_id, $type);

            if ($dependency_tasks) {
                if ($task_ids) {
                    $task_ids .= "," . $dependency_tasks;
                } else {
                    $task_ids = $dependency_tasks;
                }
            }

            return $task_ids;
        }
    }

    private function _make_dependency_tasks_view_data($task_ids = "", $task_id = 0, $type = "") {
        if ($task_ids) {
            $tasks = "";

            $tasks_list = $this->Tasks_model->get_details(array("task_ids" => $task_ids))->getResult();

            foreach ($tasks_list as $task) {
                $tasks .= $this->_make_dependency_tasks_row_data($task, $task_id, $type);
            }

            return $tasks;
        }
    }

    private function _make_dependency_tasks_row_data($task_info, $task_id, $type) {
        $tasks = "";

        $tasks .= "<div id='dependency-task-row-$task_info->id' class='list-group-item mb5 dependency-task-row b-a rounded' style='border-left: 5px solid $task_info->status_color !important;'>";

        if ($this->can_edit_tasks()) {
            $tasks .= ajax_anchor(get_uri("projects/delete_dependency_task/$task_info->id/$task_id/$type"), "<div class='float-end'><i data-feather='x' class='icon-16'></i></div>", array("class" => "delete-dependency-task", "title" => app_lang("delete"), "data-fade-out-on-success" => "#dependency-task-row-$task_info->id", "data-dependency-type" => $type));
        }

        $tasks .= modal_anchor(get_uri("projects/task_view"), $task_info->title, array("data-post-id" => $task_info->id, "data-modal-lg" => "1"));

        $tasks .= "</div>";

        return $tasks;
    }

    function delete_dependency_task($dependency_task_id, $task_id, $type) {
        validate_numeric_value($dependency_task_id);
        validate_numeric_value($task_id);
        $task_info = $this->Tasks_model->get_one($task_id);
        $this->init_project_permission_checker($task_info->project_id);
        if (!$this->can_edit_tasks()) {
            app_redirect("forbidden");
        }

        //the dependency task could be resided in both place
        //so, we've to search on both        
        $dependency_tasks_of_own = $task_info->$type;
        if ($type == "blocked_by") {
            $dependency_tasks_of_others = $this->Tasks_model->get_one($dependency_task_id)->blocking;
        } else {
            $dependency_tasks_of_others = $this->Tasks_model->get_one($dependency_task_id)->blocked_by;
        }

        //first check if it contains only a single task
        if (!strpos($dependency_tasks_of_own, ',') && $dependency_tasks_of_own == $dependency_task_id) {
            $data = array($type => "");
            $this->Tasks_model->update_custom_data($data, $task_id);
        } else if (!strpos($dependency_tasks_of_others, ',') && $dependency_tasks_of_others == $task_id) {
            $data = array((($type == "blocked_by") ? "blocking" : "blocked_by") => "");
            $this->Tasks_model->update_custom_data($data, $dependency_task_id);
        } else {
            //have multiple values
            $dependency_tasks_of_own_array = explode(',', $dependency_tasks_of_own);
            $dependency_tasks_of_others_array = explode(',', $dependency_tasks_of_others);

            if (in_array($dependency_task_id, $dependency_tasks_of_own_array)) {
                unset($dependency_tasks_of_own_array[array_search($dependency_task_id, $dependency_tasks_of_own_array)]);
                $dependency_tasks_of_own_array = implode(',', $dependency_tasks_of_own_array);
                $data = array($type => $dependency_tasks_of_own_array);
                $this->Tasks_model->update_custom_data($data, $task_id);
            } else if (in_array($task_id, $dependency_tasks_of_others_array)) {
                unset($dependency_tasks_of_others_array[array_search($task_id, $dependency_tasks_of_others_array)]);
                $dependency_tasks_of_others_array = implode(',', $dependency_tasks_of_others_array);
                $data = array((($type == "blocked_by") ? "blocking" : "blocked_by") => $dependency_tasks_of_others_array);
                $this->Tasks_model->update_custom_data($data, $dependency_task_id);
            }
        }

        echo json_encode(array("success" => true));
    }

    function like_comment($comment_id = 0) {
        if ($comment_id) {
            validate_numeric_value($comment_id);
            $data = array(
                "project_comment_id" => $comment_id,
                "created_by" => $this->login_user->id
            );

            $existing = $this->Likes_model->get_one_where(array_merge($data, array("deleted" => 0)));
            if ($existing->id) {
                //liked already, unlike now
                $this->Likes_model->delete($existing->id);
            } else {
                //not liked, like now
                $data["created_at"] = get_current_utc_time();
                $this->Likes_model->ci_save($data);
            }

            $options = array("id" => $comment_id, "login_user_id" => $this->login_user->id);
            $comment = $this->Project_comments_model->get_details($options)->getRow();

            return $this->template->view("projects/comments/like_comment", array("comment" => $comment));
        }
    }

    function save_gantt_task_date() {
        $task_id = $this->request->getPost("task_id");
        if (!$task_id) {
            show_404();
        }

        $task_info = $this->Tasks_model->get_one($task_id);
        $this->init_project_permission_checker($task_info->project_id);

        if (!$this->can_edit_tasks()) {
            app_redirect("forbidden");
        }

        $start_date = $this->request->getPost("start_date");
        $deadline = $this->request->getPost("deadline");

        $data = array(
            "start_date" => $start_date,
            "deadline" => $deadline,
        );

        $save_id = $this->Tasks_model->save_gantt_task_date($data, $task_id);
        if ($save_id) {

            /* Send notification
              $activity_log_id = get_array_value($data, "activity_log_id");

              $new_activity_log_id = save_custom_fields("tasks", $save_id, $this->login_user->is_admin, $this->login_user->user_type, $activity_log_id);

              log_notification("project_task_updated", array("project_id" => $task_info->project_id, "task_id" => $save_id, "activity_log_id" => $new_activity_log_id ? $new_activity_log_id : $activity_log_id));
             */

            echo json_encode(array("success" => true));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
        }
    }

    function show_my_open_timers() {
        $timers = $this->Timesheets_model->get_open_timers($this->login_user->id);
        $view_data["timers"] = $timers->getResult();
        return $this->template->view("projects/open_timers", $view_data);
    }

    function task_timesheet($task_id, $project_id) {
        validate_numeric_value($task_id);
        validate_numeric_value($project_id);

        $this->init_project_permission_checker($project_id);
        $this->init_project_settings($project_id);

        if (!$this->can_view_timesheet($project_id, true)) {
            app_redirect("forbidden");
        }
        $options = array(
            "project_id" => $project_id,
            "status" => "none_open",
            "task_id" => $task_id,
        );

        //get allowed member ids
        $members = $this->_get_members_to_manage_timesheet();
        if ($members != "all" && $this->login_user->user_type == "staff") {
            //if user has permission to access all members, query param is not required
            //client can view all timesheet
            $options["allowed_members"] = $members;
        }

        $view_data['task_timesheet'] = $this->Timesheets_model->get_details($options)->getResult();
        return $this->template->view("projects/tasks/task_timesheet", $view_data);
    }

    /* load contracts tab  */

    function contracts($project_id) {
        $this->access_only_team_members();
        if ($project_id) {
            $view_data['project_id'] = $project_id;
            $view_data['project_info'] = $this->Projects_model->get_details(array("id" => $project_id))->getRow();

            $view_data["custom_field_headers"] = $this->Custom_fields_model->get_custom_field_headers_for_table("contracts", $this->login_user->is_admin, $this->login_user->user_type);
            $view_data["custom_field_filters"] = $this->Custom_fields_model->get_custom_field_filters("contracts", $this->login_user->is_admin, $this->login_user->user_type);

            return $this->template->view("projects/contracts/index", $view_data);
        }
    }

    // pin/unpin comments
    function pin_comment($comment_id = 0) {
        if ($comment_id) {
            $data = array(
                "project_comment_id" => $comment_id,
                "pinned_by" => $this->login_user->id
            );

            $existing = $this->Pin_comments_model->get_one_where(array_merge($data, array("deleted" => 0)));

            $save_id = "";
            if ($existing->id) {
                //pinned already, unpin now
                $save_id = $this->Pin_comments_model->delete($existing->id);
            } else {
                //not pinned, pin now
                $data["created_at"] = get_current_utc_time();
                $save_id = $this->Pin_comments_model->ci_save($data);
            }

            if ($save_id) {
                $options = array("id" => $save_id);
                $pinned_comments = $this->Pin_comments_model->get_details($options)->getResult();

                $status = "pinned";

                $save_data = $this->template->view("projects/comments/pinned_comments", array("pinned_comments" => $pinned_comments));
                echo json_encode(array("success" => true, "data" => $save_data, "status" => $status));
            } else {
                echo json_encode(array("success" => false));
            }
        }
    }

    /* load tickets tab  */

    function tickets($project_id) {
        $this->access_only_team_members();
        if ($project_id) {
            validate_numeric_value($project_id);
            $view_data['project_id'] = $project_id;

            $view_data["custom_field_headers"] = $this->Custom_fields_model->get_custom_field_headers_for_table("tickets", $this->login_user->is_admin, $this->login_user->user_type);

            return $this->template->view("projects/tickets/index", $view_data);
        }
    }

    function file_category($project_id = 0) {
        $this->access_only_team_members();
        validate_numeric_value($project_id);
        $this->init_project_permission_checker($project_id);
        if (!$this->can_view_files()) {
            app_redirect("forbidden");
        }

        $view_data["project_id"] = $project_id;
        $view_data['can_add_files'] = $this->can_add_files();
        return $this->template->view("projects/files/category/index", $view_data);
    }

    function file_category_list_data($project_id = 0) {
        $this->access_only_team_members();
        validate_numeric_value($project_id);
        $this->init_project_permission_checker($project_id);
        if (!$this->can_view_files()) {
            app_redirect("forbidden");
        }

        $options = array("type" => "project");
        $list_data = $this->File_category_model->get_details($options)->getResult();
        $result = array();
        foreach ($list_data as $data) {
            $result[] = $this->_make_file_category_row($data, $project_id);
        }

        echo json_encode(array("data" => $result));
    }

    private function _file_category_row_data($id, $project_id = 0) {
        $options = array("id" => $id);
        $data = $this->File_category_model->get_details($options)->getRow();

        return $this->_make_file_category_row($data, $project_id);
    }

    private function _make_file_category_row($data, $project_id = 0) {
        $options = "";
        if ($this->can_add_files()) {
            $options .= modal_anchor(get_uri("projects/file_category_modal_form"), "<i data-feather='edit' class='icon-16'></i>", array("class" => "edit", "title" => app_lang('edit_category'), "data-post-id" => $data->id, "data-post-project_id" => $project_id));
        }

        if ($this->can_delete_files()) {
            $options .= js_anchor("<i data-feather='x' class='icon-16'></i>", array('title' => app_lang('delete_category'), "class" => "delete", "data-id" => $data->id, "data-action-url" => get_uri("projects/delete_file_category"), "data-action" => "delete", "data-post-project_id" => $project_id));
        }

        return array(
            $data->name,
            $options
        );
    }

    function file_category_modal_form() {
        $this->access_only_team_members();
        $project_id = $this->request->getPost('project_id');
        $this->init_project_permission_checker($project_id);
        if (!$this->can_add_files()) {
            app_redirect("forbidden");
        }

        $view_data['model_info'] = $this->File_category_model->get_one($this->request->getPost('id'));
        $view_data['project_id'] = $project_id;
        return $this->template->view('projects/files/category/modal_form', $view_data);
    }

    function save_file_category() {
        $this->access_only_team_members();
        $project_id = $this->request->getPost('project_id');
        $this->init_project_permission_checker($project_id);
        if (!$this->can_add_files()) {
            app_redirect("forbidden");
        }

        $id = $this->request->getPost("id");

        $data = array(
            "name" => $this->request->getPost('name'),
            "type" => "project"
        );

        $save_id = $this->File_category_model->ci_save($data, $id);

        if ($save_id) {
            echo json_encode(array("success" => true, "data" => $this->_file_category_row_data($save_id, $project_id), 'id' => $save_id, 'message' => app_lang('record_saved')));
        } else {

            echo json_encode(array("success" => false, 'message' => app_lang('error_occurred')));
        }
    }

    function delete_file_category() {
        $this->access_only_team_members();
        $project_id = $this->request->getPost('project_id');
        $this->init_project_permission_checker($project_id);
        if (!$this->can_delete_files()) {
            app_redirect("forbidden");
        }

        $id = $this->request->getPost('id');

        if ($this->request->getPost('undo')) {
            if ($this->File_category_model->delete($id, true)) {
                echo json_encode(array("success" => true, "data" => $this->_file_category_row_data($id, $project_id), "message" => app_lang('record_undone')));
            } else {
                echo json_encode(array("success" => false, app_lang('error_occurred')));
            }
        } else {
            if ($this->File_category_model->delete($id)) {
                echo json_encode(array("success" => true, 'message' => app_lang('record_deleted')));
            } else {
                echo json_encode(array("success" => false, 'message' => app_lang('record_cannot_be_deleted')));
            }
        }
    }

    /* delete multiple files */

    function delete_multiple_files($files_ids = "") {

        if ($files_ids) {

            $files_ids_array = explode('-', $files_ids);
            $files = $this->Project_files_model->get_files($files_ids_array)->getResult();
            $is_success = true;
            $is_permission_success = true;
            $project_id = get_array_value($files, 0)->project_id;
            $this->init_project_permission_checker($project_id);

            foreach ($files as $file) {

                if (!$this->can_delete_files($file->uploaded_by)) {
                    $is_permission_success = false;
                    continue; //continue to the next file
                }

                if ($this->Project_files_model->delete($file->id)) {

                    //delete the files
                    $file_path = get_setting("project_file_path");
                    delete_app_files($file_path . $file->project_id . "/", array(make_array_of_file($file)));

                    log_notification("project_file_deleted", array("project_id" => $file->project_id, "project_file_id" => $file->id));
                } else {
                    $is_success = false;
                }
            }

            if ($is_success && $is_permission_success) {
                echo json_encode(array("success" => true, 'message' => app_lang('record_deleted')));
            } else {
                if (!$is_permission_success) {
                    echo json_encode(array("success" => false, 'message' => app_lang('file_delete_permission_error_message')));
                } else {
                    echo json_encode(array("success" => false, 'message' => app_lang('record_cannot_be_deleted')));
                }
            }
        }
    }

    function import_tasks_modal_form() {
        $this->access_only_team_members();
        if (!$this->can_create_tasks(false)) {
            app_redirect("forbidden");
        }

        return $this->template->view("projects/tasks/import_tasks_modal_form");
    }

    function upload_excel_file() {
        upload_file_to_temp(true);
    }

    function download_sample_excel_file() {
        return $this->download_app_files(get_setting("system_file_path"), serialize(array(array("file_name" => "import-tasks-sample.xlsx"))));
    }

    function validate_import_tasks_file() {
        $file_name = $this->request->getPost("file_name");
        $file_ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
        if (!is_valid_file_to_upload($file_name)) {
            echo json_encode(array("success" => false, 'message' => app_lang('invalid_file_type')));
            exit();
        }

        if ($file_ext == "xlsx") {
            echo json_encode(array("success" => true));
        } else {
            echo json_encode(array("success" => false, 'message' => app_lang('please_upload_a_excel_file') . " (.xlsx)"));
        }
    }

    private function _prepare_task_data($data_row, $allowed_headers) {
        //prepare task data
        $task_data = array();
        $custom_field_values_array = array();

        foreach ($data_row as $row_data_key => $row_data_value) { //row values
            if (!$row_data_value) {
                continue;
            }

            $header_key_value = get_array_value($allowed_headers, $row_data_key);
            if (strpos($header_key_value, 'cf') !== false) { //custom field
                $explode_header_key_value = explode("-", $header_key_value);
                $custom_field_id = get_array_value($explode_header_key_value, 1);

                //modify date value
                $custom_field_info = $this->Custom_fields_model->get_one($custom_field_id);
                if ($custom_field_info->field_type === "date") {
                    $row_data_value = $this->_check_valid_date($row_data_value);
                }

                $custom_field_values_array[$custom_field_id] = $row_data_value;
            } else if ($header_key_value == "project") {
                $task_data["project_id"] = $this->_get_project_id($row_data_value);
            } else if ($header_key_value == "points") {
                $task_data["points"] = $this->_check_task_points($row_data_value);
            } else if ($header_key_value == "milestone") {
                $task_data["milestone_id"] = $this->_get_milestone_id($row_data_value);
            } else if ($header_key_value == "assigned_to") {
                $task_data["assigned_to"] = $this->_get_assigned_to_id($row_data_value);
            } else if ($header_key_value == "collaborators") {
                $task_data["collaborators"] = $this->_get_collaborators_ids($row_data_value);
            } else if ($header_key_value == "status") {
                $task_data["status_id"] = $this->_get_status_id($row_data_value);
            } else if ($header_key_value == "labels") {
                $task_data["labels"] = $this->_get_label_ids($row_data_value);
            } else if ($header_key_value == "start_date") {
                $task_data["start_date"] = $this->_check_valid_date($row_data_value);
            } else if ($header_key_value == "deadline") {
                $task_data["deadline"] = $this->_check_valid_date($row_data_value);
            } else {
                $task_data[$header_key_value] = $row_data_value;
            }
        }

        return array(
            "task_data" => $task_data,
            "custom_field_values_array" => $custom_field_values_array
        );
    }

    private function _get_existing_custom_field_id($title = "") {
        if (!$title) {
            return false;
        }

        $custom_field_data = array(
            "title" => $title,
            "related_to" => "tasks"
        );

        $existing = $this->Custom_fields_model->get_one_where(array_merge($custom_field_data, array("deleted" => 0)));
        if ($existing->id) {
            return $existing->id;
        }
    }

    private function _prepare_headers_for_submit($headers_row, $headers) {
        foreach ($headers_row as $key => $header) {
            if (!((count($headers) - 1) < $key)) { //skip default headers
                continue;
            }

            //so, it's a custom field
            //check if there is any custom field existing with the title
            //add id like cf-3
            $existing_id = $this->_get_existing_custom_field_id($header);
            if ($existing_id) {
                array_push($headers, "cf-$existing_id");
            }
        }

        return $headers;
    }

    function save_task_from_excel_file() {
        $this->access_only_team_members();
        if (!$this->can_create_tasks(false)) {
            app_redirect("forbidden");
        }

        if (!$this->validate_import_tasks_file_data(true)) {
            echo json_encode(array('success' => false, 'message' => app_lang('error_occurred')));
        }

        $file_name = $this->request->getPost('file_name');
        require_once(APPPATH . "ThirdParty/PHPOffice-PhpSpreadsheet/vendor/autoload.php");

        $temp_file_path = get_setting("temp_file_path");
        $excel_file = \PhpOffice\PhpSpreadsheet\IOFactory::load($temp_file_path . $file_name);
        $excel_file = $excel_file->getActiveSheet()->toArray();
        $allowed_headers = $this->_get_allowed_headers();
        $now = get_current_utc_time();

        $sort = 100; //random value
        
        foreach ($excel_file as $key => $value) { //rows
            if ($key === 0) { //first line is headers, modify this for custom fields and continue for the next loop
                $allowed_headers = $this->_prepare_headers_for_submit($value, $allowed_headers);
                continue;
            }

            $task_data_array = $this->_prepare_task_data($value, $allowed_headers);
            $task_data = get_array_value($task_data_array, "task_data");
            $custom_field_values_array = get_array_value($task_data_array, "custom_field_values_array");

            //couldn't prepare valid data
            if (!($task_data && count($task_data))) {
                continue;
            }

            $task_data["sort"] = $sort;
            if (!isset($task_data["status_changed_at"])) {
                $task_data["status_changed_at"] = $now;
            }
            
            //save task data
            $task_save_id = $this->Tasks_model->ci_save($task_data);
            $sort = $task_save_id;
            
            if (!$task_save_id) {
                continue;
            }

            //save custom fields
            $this->_save_custom_fields_of_task($task_save_id, $custom_field_values_array);
        }

        delete_file_from_directory($temp_file_path . $file_name); //delete temp file

        echo json_encode(array('success' => true, 'message' => app_lang("record_saved")));
    }

    private function _save_custom_fields_of_task($task_id, $custom_field_values_array) {
        if (!$custom_field_values_array) {
            return false;
        }

        foreach ($custom_field_values_array as $key => $custom_field_value) {
            $field_value_data = array(
                "related_to_type" => "tasks",
                "related_to_id" => $task_id,
                "custom_field_id" => $key,
                "value" => $custom_field_value
            );

            $field_value_data = clean_data($field_value_data);

            $this->Custom_field_values_model->ci_save($field_value_data);
        }
    }

    private function _get_project_id($project = "") {
        if (!$project) {
            return false;
        }

        $existing_project = $this->Projects_model->get_one_where(array("title" => $project, "deleted" => 0));
        if ($existing_project->id) {
            //project exists, check permission to access this project
            $this->init_project_permission_checker($existing_project->id);
            if ($this->can_create_tasks()) {
                return $existing_project->id;
            }
        } else {
            return false;
        }
    }

    private function _get_milestone_id($milestone = "") {
        if (!$milestone) {
            return false;
        }

        $existing_milestone = $this->Milestones_model->get_one_where(array("title" => $milestone, "deleted" => 0));
        if ($existing_milestone->id) {
            //milestone exists, add the milestone id
            return $existing_milestone->id;
        } else {
            return false;
        }
    }

    private function _get_assigned_to_id($assigned_to = "") {
        $assigned_to = trim($assigned_to);
        if (!$assigned_to) {
            return false;
        }

        $existing_user = $this->Users_model->get_user_from_full_name($assigned_to);
        if ($existing_user) {
            return $existing_user->id;
        } else {
            return false;
        }
    }

    private function _check_task_points($points = "") {
        if (!$points) {
            return false;
        }

        if (get_setting("task_point_range") >= $points) {
            return $points;
        } else {
            return false;
        }
    }

    private function _get_collaborators_ids($collaborators_data) {
        $explode_collaborators = explode(", ", $collaborators_data);
        if (!($explode_collaborators && count($explode_collaborators))) {
            return false;
        }

        $groups_ids = "";

        foreach ($explode_collaborators as $collaborator) {
            $collaborator = trim($collaborator);

            $existing_user = $this->Users_model->get_user_from_full_name($collaborator);
            if ($existing_user) {
                //user exists, add the user id to collaborator ids
                if ($groups_ids) {
                    $groups_ids .= ",";
                }
                $groups_ids .= $existing_user->id;
            } else {
                //flag error that anyone of the list isn't exists
                return false;
            }
        }

        if ($groups_ids) {
            return $groups_ids;
        }
    }

    private function _get_status_id($status = "") {
        if (!$status) {
            return false;
        }

        $existing_status = $this->Task_status_model->get_one_where(array("title" => $status, "deleted" => 0));
        if ($existing_status->id) {
            //status exists, add the status id
            return $existing_status->id;
        } else {
            return false;
        }
    }

    private function _get_label_ids($labels = "") {
        $explode_labels = explode(", ", $labels);
        if (!($explode_labels && count($explode_labels))) {
            return false;
        }

        $labels_ids = "";

        foreach ($explode_labels as $label) {
            $label = trim($label);
            $labels_id = "";

            $existing_label = $this->Labels_model->get_one_where(array("title" => $label, "context" => "task", "deleted" => 0));
            if ($existing_label->id) {
                //existing label, add the labels id
                $labels_id = $existing_label->id;
            } else {
                //not exists, create new
                $label_data = array("title" => $label, "context" => "task", "color" => "#83c340");
                $labels_id = $this->Labels_model->ci_save($label_data);
            }

            if ($labels_ids) {
                $labels_ids .= ",";
            }
            $labels_ids .= $labels_id;
        }

        return $labels_ids;
    }

    private function _get_allowed_headers() {
        return array(
            "title",
            "description",
            "project",
            "points",
            "milestone",
            "assigned_to",
            "collaborators",
            "status",
            "labels",
            "start_date",
            "deadline"
        );
    }

    private function _store_headers_position($headers_row = array()) {
        $allowed_headers = $this->_get_allowed_headers();

        //check if all headers are correct and on the right position
        $final_headers = array();
        foreach ($headers_row as $key => $header) {
            if (!$header) {
                continue;
            }

            $key_value = str_replace(' ', '_', strtolower(trim($header, " ")));
            $header_on_this_position = get_array_value($allowed_headers, $key);
            $header_array = array("key_value" => $header_on_this_position, "value" => $header);

            if ($header_on_this_position == $key_value) {
                //allowed headers
                //the required headers should be on the correct positions
                //the rest headers will be treated as custom fields
                //pushed header at last of this loop
            } else if (((count($allowed_headers) - 1) < $key) && $key_value) {
                //custom fields headers
                //check if there is any existing custom field with this title
                $existing_id = $this->_get_existing_custom_field_id(trim($header, " "));
                if ($existing_id) {
                    $header_array["custom_field_id"] = $existing_id;
                } else {
                    $header_array["has_error"] = true;
                    $header_array["custom_field"] = true;
                }
            } else { //invalid header, flag as red
                $header_array["has_error"] = true;
            }

            if ($key_value) {
                array_push($final_headers, $header_array);
            }
        }

        return $final_headers;
    }

    function validate_import_tasks_file_data($check_on_submit = false) {
        $table_data = "";
        $error_message = "";
        $headers = array();
        $got_error_header = false; //we've to check the valid headers first, and a single header at a time
        $got_error_table_data = false;

        $file_name = $this->request->getPost("file_name");

        require_once(APPPATH . "ThirdParty/PHPOffice-PhpSpreadsheet/vendor/autoload.php");

        $temp_file_path = get_setting("temp_file_path");
        $excel_file = \PhpOffice\PhpSpreadsheet\IOFactory::load($temp_file_path . $file_name);
        $excel_file = $excel_file->getActiveSheet()->toArray();

        $table_data .= '<table class="table table-responsive table-bordered table-hover" style="width: 100%; color: #444;">';

        $table_data_header_array = array();
        $table_data_body_array = array();

        foreach ($excel_file as $row_key => $value) {
            if ($row_key == 0) { //validate headers
                $headers = $this->_store_headers_position($value);

                foreach ($headers as $row_data) {
                    $has_error_class = false;
                    if (get_array_value($row_data, "has_error") && !$got_error_header) {
                        $has_error_class = true;
                        $got_error_header = true;

                        if (get_array_value($row_data, "custom_field")) {
                            $error_message = app_lang("no_such_custom_field_found");
                        } else {
                            $error_message = sprintf(app_lang("import_client_error_header"), app_lang(get_array_value($row_data, "key_value")));
                        }
                    }

                    array_push($table_data_header_array, array("has_error_class" => $has_error_class, "value" => get_array_value($row_data, "value")));
                }
            } else { //validate data
                if (!array_filter($value)) {
                    continue;
                }

                $error_message_on_this_row = "<ol class='pl15'>";
                $has_contact_first_name = get_array_value($value, 1) ? true : false;

                foreach ($value as $key => $row_data) {
                    $has_error_class = false;

                    if (!$got_error_header) {
                        $row_data_validation = $this->_row_data_validation_and_get_error_message($key, $row_data, $has_contact_first_name, $headers);
                        if ($row_data_validation) {
                            $has_error_class = true;
                            $error_message_on_this_row .= "<li>" . $row_data_validation . "</li>";
                            $got_error_table_data = true;
                        }
                    }

                    if (count($headers) > $key) {
                        $table_data_body_array[$row_key][] = array("has_error_class" => $has_error_class, "value" => $row_data);
                    }
                }

                $error_message_on_this_row .= "</ol>";

                //error messages for this row
                if ($got_error_table_data) {
                    $table_data_body_array[$row_key][] = array("has_error_text" => true, "value" => $error_message_on_this_row);
                }
            }
        }

        //return false if any error found on submitting file
        if ($check_on_submit) {
            return ($got_error_header || $got_error_table_data) ? false : true;
        }

        //add error header if there is any error in table body
        if ($got_error_table_data) {
            array_push($table_data_header_array, array("has_error_text" => true, "value" => app_lang("error")));
        }

        //add headers to table
        $table_data .= "<tr>";
        foreach ($table_data_header_array as $table_data_header) {
            $error_class = get_array_value($table_data_header, "has_error_class") ? "error" : "";
            $error_text = get_array_value($table_data_header, "has_error_text") ? "text-danger" : "";
            $value = get_array_value($table_data_header, "value");
            $table_data .= "<th class='$error_class $error_text'>" . $value . "</th>";
        }
        $table_data .= "</tr>";

        //add body data to table
        foreach ($table_data_body_array as $table_data_body_row) {
            $table_data .= "<tr>";
            $error_text = "";

            foreach ($table_data_body_row as $table_data_body_row_data) {
                $error_class = get_array_value($table_data_body_row_data, "has_error_class") ? "error" : "";
                $error_text = get_array_value($table_data_body_row_data, "has_error_text") ? "text-danger" : "";
                $value = get_array_value($table_data_body_row_data, "value");
                $table_data .= "<td class='$error_class $error_text'>" . $value . "</td>";
            }

            if ($got_error_table_data && !$error_text) {
                $table_data .= "<td></td>";
            }

            $table_data .= "</tr>";
        }

        //add error message for header
        if ($error_message) {
            $total_columns = count($table_data_header_array);
            $table_data .= "<tr><td class='text-danger' colspan='$total_columns'><i data-feather='alert-triangle' class='icon-16'></i> " . $error_message . "</td></tr>";
        }

        $table_data .= "</table>";

        echo json_encode(array("success" => true, 'table_data' => $table_data, 'got_error' => ($got_error_header || $got_error_table_data) ? true : false));
    }

    private function _row_data_validation_and_get_error_message($key, $data, $headers = array()) {
        $allowed_headers = $this->_get_allowed_headers();
        $header_value = get_array_value($allowed_headers, $key);

        //required fields
        if (($header_value == "title" || $header_value == "project" || $header_value == "points" || $header_value == "status") && !$data) {
            return sprintf(app_lang("import_error_field_required"), app_lang($header_value));
        }

        //check dates
        if (($header_value == "start_date" || $header_value == "end_date") && !$this->_check_valid_date($data)) {
            return app_lang("import_date_error_message");
        }

        //existance required on this fields
        if ($data && (
                ($header_value == "project" && !$this->_get_project_id($data)) ||
                ($header_value == "status" && !$this->_get_status_id($data)) ||
                ($header_value == "milestone" && !$this->_get_milestone_id($data)) ||
                ($header_value == "assigned_to" && !$this->_get_assigned_to_id($data)) ||
                ($header_value == "collaborators" && !$this->_get_collaborators_ids($data))
                )) {
            if ($header_value == "assigned_to" || $header_value == "collaborators") {
                return sprintf(app_lang("import_not_exists_error_message"), app_lang("user"));
            } else {
                return sprintf(app_lang("import_not_exists_error_message"), app_lang($header_value));
            }
        }

        //valid points is required
        if ($header_value == "points" && !$this->_check_task_points($data)) {
            return app_lang("import_task_points_error_message");
        }

        //there has no date field on default import fields
        //check on custom fields
        if (((count($allowed_headers) - 1) < $key) && $data) {
            $header_info = get_array_value($headers, $key);
            $custom_field_info = $this->Custom_fields_model->get_one(get_array_value($header_info, "custom_field_id"));
            if ($custom_field_info->field_type === "date" && !$this->_check_valid_date($data)) {
                return app_lang("import_date_error_message");
            }
        }
    }

    private function has_client_feedback_access_permission() {
        if ($this->login_user->user_type != "client") {
            return get_array_value($this->login_user->permissions, "client_feedback_access_permission");
        }
    }

    /* Tasks awaiting review page */
    function tasks_in_review($filter = "mine") {
        $this->access_only_team_members();

        $view_data = array();
        $view_data["filter"] = $filter;
        $view_data["is_admin"] = $this->login_user->is_admin;
        $view_data["can_create_tasks"] = $this->can_create_tasks(false);

        // Build Project dropdown
        $projects = $this->Tasks_model->get_my_projects_dropdown_list($this->login_user->id)->getResult();
        $projects_dropdown = array(array("id" => "", "text" => "- " . app_lang("project") . " -"));
        foreach ($projects as $project) {
            if ($project->project_id && $project->project_title) {
                $projects_dropdown[] = array("id" => $project->project_id, "text" => $project->project_title);
            }
        }
        $view_data['projects_dropdown'] = json_encode($projects_dropdown);

        // Build Team Members dropdown (Member filter)
        $filter_user_id = $this->request->getGet('specific_user_id') ?: $this->request->getGet('assigned_to');
        $team_members_dropdown = array(array("id" => "", "text" => "- " . app_lang("team_member") . " -"));
        $assigned_to_list = $this->Users_model->get_dropdown_list(array("first_name", "last_name"), "id", array("deleted" => 0, "user_type" => "staff"));
        foreach ($assigned_to_list as $key => $value) {
            if ($filter_user_id && $key == $filter_user_id) {
                $team_members_dropdown[] = array("id" => $key, "text" => $value, "isSelected" => true);
            } else {
                $team_members_dropdown[] = array("id" => $key, "text" => $value);
            }
        }
        $view_data['team_members_dropdown'] = json_encode($team_members_dropdown);
        $view_data['selected_user_id'] = $filter_user_id;

        // Build Quick Submitted dropdown
        $submitted_dropdown = array(
            array("id" => "", "text" => "- " . app_lang("submitted_filter") . " -"),
            array("id" => "today", "text" => app_lang("today")),
            array("id" => "yesterday", "text" => app_lang("yesterday")),
            array("id" => "last_7_days", "text" => app_lang("last_7_days")),
            array("id" => "older", "text" => app_lang("older"))
        );
        $view_data['submitted_dropdown'] = json_encode($submitted_dropdown);

        return $this->template->rander("projects/tasks/tasks_in_review", $view_data);
    }

    function tasks_in_review_list_data($filter = "mine") {
        $this->access_only_team_members();

        $options = array();
        if ($filter === "all" && $this->login_user->is_admin) {
            $options["awaiting_review_all"] = true;
        } else {
            $options["awaiting_review_for_user_id"] = $this->login_user->id;
        }

        $specific_user_id = $this->request->getPost('specific_user_id') ?: $this->request->getGet('specific_user_id');
        if ($specific_user_id) {
            $options["specific_user_id"] = $specific_user_id;
        }

        $project_id = $this->request->getPost('project_id');
        if ($project_id) {
            $options["project_id"] = $project_id;
        }

        $from_date = $this->request->getPost('from_date') ?: $this->request->getPost('start_date');
        $to_date = $this->request->getPost('to_date') ?: $this->request->getPost('end_date');
        if ($from_date) {
            $options["submitted_from"] = $from_date;
        }
        if ($to_date) {
            $options["submitted_to"] = $to_date;
        }

        $submitted_filter = $this->request->getPost('submitted_filter');
        if ($submitted_filter) {
            $options["submitted_filter"] = $submitted_filter;
        }

        $all_options = append_server_side_filtering_commmon_params($options);
        $result = $this->Tasks_model->get_details($all_options);

        if (get_array_value($all_options, "server_side")) {
            $list_data = is_array($result) ? get_array_value($result, "data") : (is_object($result) ? $result->getResult() : array());
        } else {
            $list_data = is_object($result) ? $result->getResult() : (is_array($result) ? get_array_value($result, "data") : array());
        }

        $this->_load_open_timers_for_task_list($list_data);
        $this->_load_created_times_for_task_list($list_data);

        $result_data = array();
        foreach ($list_data as $data) {
            $result_data[] = $this->_make_task_in_review_row($data);
        }

        $response = array("data" => $result_data);
        if (is_array($result) && isset($result["recordsTotal"])) {
            $response["recordsTotal"] = $result["recordsTotal"];
            $response["recordsFiltered"] = $result["recordsFiltered"];
        }

        echo json_encode($response);
    }

    private function _make_task_in_review_row($data) {
        $title = modal_anchor(get_uri("projects/task_view"), $data->title, array("title" => app_lang('task_info') . " #$data->id", "data-post-id" => $data->id));

        $open_timers = get_array_value($this->open_timers_by_task, (int) $data->id);
        if ($open_timers && function_exists("get_task_running_timer_list_indicator_html")) {
            $title .= get_task_running_timer_list_indicator_html($open_timers);
        }

        $project_title = anchor(get_uri("projects/view/" . $data->project_id), $data->project_title);

        $assigned_to = "-";
        if ($data->assigned_to) {
            $image_url = get_avatar($data->assigned_to_avatar);
            $assigned_to_user = "<span class='avatar avatar-xs mr10'><img src='$image_url' alt='...'></span> " . ($data->assigned_to_user ?: "-");
            $assigned_to = get_team_member_profile_link($data->assigned_to, $assigned_to_user);
        }

        $submitted_at = "-";
        if (!empty($data->submitted_for_review_at) && $data->submitted_for_review_at !== "0000-00-00 00:00:00") {
            $submitted_at = format_to_relative_time($data->submitted_for_review_at);
        } else if (!empty($data->status_changed_at) && $data->status_changed_at !== "0000-00-00 00:00:00") {
            $submitted_at = format_to_relative_time($data->status_changed_at);
        }

        $deadline_text = "-";
        if ($data->deadline) {
            $deadline_text = format_to_date($data->deadline, false);
            if (!empty($data->end_time) && $data->end_time !== "00:00:00") {
                $deadline_text .= " " . format_to_time($data->deadline . " " . $data->end_time, false);
            }
        }

        $points = isset($data->points) ? format_task_point_value($data->points) : "-";
        $approve_attrs = ' data-id="' . $data->id . '"';
        if (function_exists("get_task_projected_award_display")) {
            $proj = get_task_projected_award_display($data);
            $tooltip = !empty($proj["tooltip"]) ? htmlspecialchars($proj["tooltip"]) : "";
            $reason_sub = !empty($proj["reason"])
                ? '<div class="small text-off">' . htmlspecialchars($proj["reason"]) . '</div>'
                : "";
            $display_points = !empty($proj["held_label"])
                ? $proj["held_label"]
                : ($proj["queue_label_short"] ?? $proj["queue_label"]);
            $points = '<span title="' . $tooltip . '">' . htmlspecialchars($display_points)
                . '</span>' . $reason_sub;
            $assignee_name = !empty($data->assigned_to_user) ? $data->assigned_to_user : ($proj["assignee_name"] ?? "");
            $approve_attrs .= ' data-award="' . htmlspecialchars($proj["award_label"]) . '"'
                . ' data-original="' . htmlspecialchars($proj["original_label"]) . '"'
                . ' data-assignee-name="' . htmlspecialchars($assignee_name) . '"'
                . ' data-confirm-needed="' . (!empty($proj["confirm_needed"]) ? "1" : "0") . '"';
        } else if (function_exists("get_task_held_points_display")) {
            $held = get_task_held_points_display($data);
            if (!empty($held["is_held"])) {
                $points = htmlspecialchars($held["label"]);
            }
        }

        $actions = "";
        $actions .= '<button type="button" class="btn btn-sm btn-success me-2 approve-task-btn"' . $approve_attrs . '>' . app_lang("approve") . '</button>';
        $actions .= '<button type="button" class="btn btn-sm btn-warning text-white request-changes-task-btn" data-id="' . $data->id . '">' . app_lang("request_changes") . '</button>';

        return array(
            $data->id,
            $title,
            $project_title,
            $assigned_to,
            $submitted_at,
            $deadline_text,
            $points,
            $actions
        );
    }

    function approve_task_review($id = 0) {
        $this->access_only_team_members();
        validate_numeric_value($id);

        $task_info = $this->Tasks_model->get_one($id);
        if (!$task_info || !$task_info->id) {
            echo json_encode(array("success" => false, "message" => app_lang("record_not_found")));
            return false;
        }

        if (!$this->login_user->is_admin && (int)$this->login_user->id !== (int)$task_info->created_by) {
            echo json_encode(array("success" => false, "message" => app_lang("only_creator_or_admin_can_mark_task_done")));
            return false;
        }

        $done_status_id = function_exists('get_done_task_status_id') ? (int) get_done_task_status_id() : 0;

        // Double-submit protection: already Done → do not re-award points or send another message
        if ($done_status_id && (int) $task_info->status_id === $done_status_id) {
            echo json_encode(array(
                "success" => true,
                "message" => app_lang("record_saved"),
                "id" => (int) $task_info->id,
                "already_approved" => true
            ));
            return true;
        }

        $now = get_current_utc_time();

        $data = array(
            "status_id" => $done_status_id,
            "status_changed_at" => $now
        );

        // Phase 17C: lock timer/lateness & review clock freeze before Done
        if (function_exists("ensure_task_points_review_rules_locked")) {
            ensure_task_points_review_rules_locked($task_info);
        }
        if (function_exists("apply_task_points_review_rules_on_status_change")) {
            apply_task_points_review_rules_on_status_change($task_info, $done_status_id, $data, $now);
        }
        if (function_exists("lock_task_points_review_rules") && function_exists("is_task_points_review_rules_applicable")
            && is_task_points_review_rules_applicable($task_info)) {
            lock_task_points_review_rules($task_info, $data, $now);
        }

        $save_id = $this->Tasks_model->ci_save($data, $id);
        if ($save_id) {
            if (function_exists("sync_task_point_award")) {
                sync_task_point_award($save_id);
            }
            log_notification("project_task_finished", array("project_id" => $task_info->project_id, "task_id" => $save_id));

            $response = array("success" => true, "message" => app_lang("record_saved"), "id" => $save_id);

            // Optional message/files to assignee (never undo approval on failure)
            $message_result = $this->_send_approval_message_to_assignee($task_info, $save_id);
            if (!empty($message_result["warning"])) {
                $response["message"] = $message_result["warning"];
                $response["message_warning"] = $message_result["warning"];
            }
            if (!empty($message_result["message_id"])) {
                $response["message_id"] = $message_result["message_id"];
            }

            echo json_encode($response);
        } else {
            echo json_encode(array("success" => false, "message" => app_lang("error_occurred")));
        }
    }

    /**
     * After Approve: optionally message the assignee via the normal Messages path.
     * Never throws; never blocks/undoes approval.
     *
     * @param object $task_info Task row as loaded before approve
     * @param int $task_id Saved task id
     * @return array{warning?:string,message_id?:int,skipped?:bool}
     */
    private function _send_approval_message_to_assignee($task_info, $task_id) {
        $approval_message = trim((string) $this->request->getPost("approval_message"));
        $file_names = $this->request->getPost("file_names");
        $has_files = is_array($file_names) && get_array_value($file_names, 0);

        if ($approval_message === "" && !$has_files) {
            return array("skipped" => true);
        }

        $assignee_id = (int) ($task_info->assigned_to ?? 0);
        if ($assignee_id <= 0) {
            return array("warning" => app_lang("approved_but_message_skipped_no_assignee"));
        }
        if ($assignee_id === (int) $this->login_user->id) {
            return array("warning" => app_lang("approved_but_message_skipped_self"));
        }

        $assignee = $this->Users_model->get_one($assignee_id);
        if (!$assignee || !(int) $assignee->id || (int) $assignee->deleted === 1) {
            return array("warning" => app_lang("approved_but_message_skipped_deleted_assignee"));
        }

        try {
            // Reject disallowed types the same way Messages does (dropzone validates; belt-and-suspenders here)
            if ($has_files && is_array($file_names)) {
                foreach ($file_names as $fname) {
                    if ($fname && !is_valid_file_to_upload($fname)) {
                        return array("warning" => app_lang("approved_but_message_could_not_be_sent"));
                    }
                }
            }

            $target_path = get_setting("timeline_file_path");
            $files_data = move_files_from_temp_dir_to_permanent_dir($target_path, "message");

            $title = (string) ($task_info->title ?? "");
            if (function_exists("mb_substr")) {
                $title = mb_substr($title, 0, 120);
            } else {
                $title = substr($title, 0, 120);
            }
            $header = "Task approved: #" . (int) $task_id . " " . $title;
            if (function_exists("mb_substr")) {
                $header = mb_substr($header, 0, 200);
            } else {
                $header = substr($header, 0, 200);
            }

            // Escape user text; no raw HTML. Body: header, optional typed message, task link.
            $safe_typed = htmlspecialchars($approval_message, ENT_QUOTES, "UTF-8");
            $task_url = get_uri("projects/task_view/" . (int) $task_id);
            $safe_body = $header;
            if ($safe_typed !== "") {
                $safe_body .= "\n\n" . $safe_typed;
            }
            $safe_body .= "\n\nTask: " . $task_url;

            // One conversation per person: reply into open root thread if present
            $root = $this->Messages_model->get_open_thread_between_users($this->login_user->id, $assignee_id);
            $parent_message_id = ($root && !empty($root->id)) ? (int) $root->id : 0;

            $message_data = array(
                "from_user_id" => $this->login_user->id,
                "to_user_id" => $assignee_id,
                "message_id" => $parent_message_id,
                "subject" => $parent_message_id ? "" : "Task review messages",
                "message" => $safe_body,
                "created_at" => get_current_utc_time(),
                "deleted_by_users" => "",
            );
            $message_data = clean_data($message_data);
            $message_data["files"] = $files_data; // don't clean serialized files
            // clean_data may cast message_id; restore intentional parent id
            $message_data["message_id"] = $parent_message_id;

            $save_id = $this->Messages_model->ci_save($message_data);
            if (!$save_id) {
                return array("warning" => app_lang("approved_but_message_could_not_be_sent"));
            }

            if ($parent_message_id) {
                // Same as Messages::reply — revive thread if soft-deleted and notify as reply
                $this->Messages_model->clear_deleted_status($parent_message_id);
                log_notification("message_reply_sent", array(
                    "actual_message_id" => $save_id,
                    "parent_message_id" => $parent_message_id
                ));
                if (get_setting("enable_chat_via_pusher") && get_setting("enable_push_notification")) {
                    send_message_via_pusher($assignee_id, $message_data, $parent_message_id);
                }
            } else {
                log_notification("new_message_sent", array("actual_message_id" => $save_id));
                if (get_setting("enable_chat_via_pusher") && get_setting("enable_push_notification")) {
                    send_message_via_pusher($assignee_id, $message_data, $save_id);
                }
            }

            return array(
                "message_id" => (int) $save_id,
                "thread_id" => $parent_message_id ? $parent_message_id : (int) $save_id
            );
        } catch (\Throwable $ex) {
            log_message("error", "approve_task_review message send failed: " . $ex->getMessage());
            return array("warning" => app_lang("approved_but_message_could_not_be_sent"));
        }
    }

    function request_task_changes($id = 0) {
        $this->access_only_team_members();
        validate_numeric_value($id);

        $task_info = $this->Tasks_model->get_one($id);
        if (!$task_info || !$task_info->id) {
            echo json_encode(array("success" => false, "message" => app_lang("record_not_found")));
            return false;
        }

        if (!$this->login_user->is_admin && (int)$this->login_user->id !== (int)$task_info->created_by) {
            echo json_encode(array("success" => false, "message" => app_lang("only_creator_or_admin_can_mark_task_done")));
            return false;
        }

        $changes_status_id = function_exists('get_changes_task_status_id') ? (int) get_changes_task_status_id() : 0;
        $now = get_current_utc_time();

        $data = array(
            "status_id" => $changes_status_id,
            "status_changed_at" => $now
        );
        if (function_exists('apply_review_stamp_on_status_change')) {
            apply_review_stamp_on_status_change($task_info, $changes_status_id, $data, $now);
        }
        if (function_exists('apply_task_points_review_rules_on_status_change')) {
            apply_task_points_review_rules_on_status_change($task_info, $changes_status_id, $data, $now);
        }

        $comment = trim((string) $this->request->getPost('comment'));
        if ($comment !== "") {
            $comment_data = array(
                "created_by" => $this->login_user->id,
                "created_at" => $now,
                "project_id" => $task_info->project_id,
                "task_id" => $id,
                "description" => $comment
            );
            $this->Project_comments_model->save_comment($comment_data);
        }

        $save_id = $this->Tasks_model->ci_save($data, $id);
        if ($save_id) {
            if (function_exists("sync_task_point_award")) {
                sync_task_point_award($save_id);
            }
            log_notification("project_task_changes_requested", array("project_id" => $task_info->project_id, "task_id" => $save_id), $this->login_user->id);
            echo json_encode(array("success" => true, "message" => app_lang("record_saved"), "id" => $save_id));
        } else {
            echo json_encode(array("success" => false, "message" => app_lang("error_occurred")));
        }
    }

}

/* End of file projects.php */
/* Location: ./app/controllers/projects.php */