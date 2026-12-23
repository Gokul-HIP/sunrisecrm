<?php
$comment_type = "";
$context_id = 0;
if (isset($task_id)) {
    $comment_type = "task";
    $context_id = (int) $task_id;
} else if (isset($file_id)) {
    $comment_type = "file";
    $context_id = (int) $file_id;
} else if (isset($customer_feedback_id)) {
    $comment_type = "customer_feedback";
    $context_id = (int) $customer_feedback_id;
} else {
    $comment_type = "project";
    $context_id = isset($project_id) ? (int) $project_id : 0;
}
$form_uid = $comment_type . "-" . $context_id . "-" . substr(md5(uniqid("", true)), 0, 8);
?>

<div id="<?php echo $form_uid . "-comment-form-container"; ?>" class="<?php echo $comment_type . "-comment-form-container"; ?>">
    <?php echo form_open(get_uri("projects/save_comment"), array("id" => $form_uid . "-comment-form", "class" => "general-form", "role" => "form")); ?>
    <div class="d-flex b-b comment-form-container">
        <div class="flex-shrink-0 d-none d-sm-block">
            <div class="avatar  <?php echo isset($project_id) || isset($customer_feedback_id) ? " avatar-md" : " avatar-sm"; ?>  pr15 d-table-cell">
                <img src="<?php echo get_avatar($login_user->image); ?>" alt="..." />
            </div>
        </div>
        <div class="w-100">
            <div id="<?php echo $form_uid . "-dropzone"; ?>" class="post-dropzone mb-3 form-group">
                <input type="hidden" name="project_id" value="<?php echo isset($project_id) ? $project_id : 0; ?>">
                <input type="hidden" name="file_id" value="<?php echo isset($file_id) ? $file_id : 0; ?>">
                <input type="hidden" name="task_id" value="<?php echo isset($task_id) ? $task_id : 0; ?>">
                <input type="hidden" name="customer_feedback_id" value="<?php echo isset($customer_feedback_id) ? $customer_feedback_id : 0; ?>">
                <input type="hidden" name="reload_list" value="1">
                <?php
                echo form_textarea(array(
                    "id" => "comment_description_" . $form_uid,
                    "name" => "description",
                    "class" => "form-control comment_description",
                    "placeholder" => app_lang('write_a_comment'),
                    "data-rule-required" => true,
                    "data-msg-required" => app_lang("field_required"),
                    "data-rich-text-editor" => true,
                    "data-mention" => true,
                    "data-mention-source" => get_uri("projects/get_member_suggestion_to_mention"),
                    "data-mention-project_id" => $project_id
                ));
                ?>
                <?php echo view("includes/dropzone_preview"); ?>
                <footer class="card-footer b-a clearfix">
                    <?php if ($comment_type != "file") { ?>
                        <button class="btn btn-default upload-file-button float-start me-auto btn-sm round" type="button" style="color:#7988a2"><i data-feather="camera" class='icon-16'></i> <?php echo app_lang("upload_file"); ?></button>
                    <?php } ?>
                    <button class="btn btn-primary float-end btn-sm" type="submit"><i data-feather="send" class='icon-16'></i> <?php echo app_lang("post_comment"); ?></button>
                </footer>
            </div>
        </div>
    </div>
    <?php echo form_close(); ?>
</div>

<script type="text/javascript">
    $(document).ready(function () {
        var $formContainer = $("#<?php echo $form_uid . "-comment-form-container"; ?>");
        var $form = $("#<?php echo $form_uid . "-comment-form"; ?>");
        var $commentInput = $("#comment_description_<?php echo $form_uid; ?>");

        $commentInput.appMention({
            source: "<?php echo_uri("projects/get_member_suggestion_to_mention"); ?>",
            data: {project_id: <?php echo (int) $project_id; ?>}
        });

        var dropzone;
<?php if ($comment_type != "file") { ?>
            var uploadUrl = "<?php echo get_uri("projects/upload_file" . ($comment_type === "task" ? "?context=task_comment" : "")); ?>";
            var validationUrl = "<?php echo get_uri("projects/validate_project_file" . ($comment_type === "task" ? "?context=task_comment" : "")); ?>";
            var dropzoneOptions = <?php echo $comment_type === "task" ? '{chunking: true, maxFileSizeByExtension: {mp4: 20 * 1024 * 1024}, defaultMaxFileSize: 10 * 1024 * 1024}' : '{}'; ?>;
            dropzone = attachDropzoneWithForm("#<?php echo $form_uid . "-dropzone"; ?>", uploadUrl, validationUrl, dropzoneOptions);
<?php } ?>

        $form.appForm({
            isModal: false,
            onSuccess: function (result) {
<?php if ($comment_type === "task") { ?>
                    window.location.hash = ""; //prevent highlighting here
<?php } ?>

                $form.find(".comment_description").val("");

                if ($("#file-preview-comment-container").length) {
                    $("#file-preview-comment-container").prepend(result.data);
                    initScrollbarOnCommentContainer();
                } else {
                    $(result.data).insertAfter($formContainer);
                }

                appAlert.success(result.message, {duration: 10000});

                if (dropzone) {
                    dropzone.removeAllFiles();
                }
            }
        });
    });
</script>