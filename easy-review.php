<?php
/*
Plugin Name: Easy Review
Description: Easily review a page build with comments and markup.
Version: 1.0.1
Requires at least: 5.8
Requires PHP: 7.0
Author: Luke Wagner
Author URI: https://lukeawagner.com
License: GPL2
Update URI: https://github.com/Lukeawagner12/Easy-Review
*/

if (!defined('ABSPATH')) {
    exit;
}

/*
 * Updates come from GitHub releases instead of WordPress.org.
 * To ship an update: raise "Version" above, commit, push, then publish a
 * GitHub release tagged with the same version (e.g. v1.0.1). The release
 * workflow in .github/workflows attaches easy-review.zip, and sites see the
 * update on their Plugins page within about 12 hours.
 *
 * "Update URI" stops WordPress.org from offering a different plugin that
 * happens to share the easy-review name as an "update" to this one.
 */
require_once plugin_dir_path(__FILE__) . 'vendor/plugin-update-checker/plugin-update-checker.php';

$easy_review_update_checker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
    'https://github.com/Lukeawagner12/Easy-Review/',
    __FILE__,
    'easy-review'
);
$easy_review_update_checker->setBranch('main');
// Only offer releases that have the clean zip built by the release workflow.
// If that workflow fails, sites see no update rather than GitHub's raw source archive.
$easy_review_update_checker->getVcsApi()->enableReleaseAssets(
    '/^easy-review\.zip$/',
    \YahnisElsts\PluginUpdateChecker\v5p7\Vcs\Api::REQUIRE_RELEASE_ASSETS
);

function easy_review_scripts() {
    if (is_admin()) {
        return;
    }

    $object_id = get_queried_object_id();

    $options = get_option('easy_review_options');

    $department_colors = [
        'copy' => $options['copy_review_color'] ?? '#0000ff',
        'design' => $options['design_review_color'] ?? '#ff0000',
        'development' => $options['development_review_color'] ?? '#00ff00',
        'general' => $options['general_review_color'] ?? '#808080',
    ];

    if (is_singular()) {
        $storage_key = 'page_annotations_' . $object_id;
    } elseif (is_post_type_archive()) {
        $storage_key = 'archive_annotations_' . get_post_type();
    } elseif (is_category()) {
        $storage_key = 'category_annotations_' . $object_id;
    } elseif (is_tag()) {
        $storage_key = 'tag_annotations_' . $object_id;
    } else {
        $storage_key = 'global_annotations_' . md5($_SERVER['REQUEST_URI']);
    }
    $annotations = get_option($storage_key, []);

wp_enqueue_script(
    'easy-review-click-detection',
    plugins_url('/js/click-detection.js', __FILE__),
    [],
    filemtime(plugin_dir_path(__FILE__) . 'js/click-detection.js'),
    true
);

wp_enqueue_style(
    'review-style',
    plugins_url('/css/review.css', __FILE__),
    [],
    filemtime(plugin_dir_path(__FILE__) . 'css/review.css'),
    'all'
);

    wp_localize_script(
        'easy-review-click-detection',
        'easyReviewData',
        [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('easy_review'),
            'storage_key' => $storage_key,
            'saved_annotations' => is_array($annotations) ? $annotations : [],
            'department_colors' => $department_colors,
            'enable_reviews' => !empty($options['enable_frontend_reviews']),
            'clock_svg' => plugins_url('/images/time-fast-svgrepo-com.svg', __FILE__),
            'close_svg' => plugins_url('/images/close-circle-svgrepo-com.svg', __FILE__),
            'minus_svg' => plugins_url('/images/minus-circle-svgrepo-com.svg', __FILE__),
            'edit_svg' => plugins_url('/images/edit-text-bar-1372-svgrepo-com.svg', __FILE__),
            'maximize_svg' => plugins_url('/images/maximize-copy-svgrepo-com.svg', __FILE__),
            'minimize_svg' => plugins_url('/images/minimize-svgrepo-com.svg', __FILE__),
            'trash_svg' => plugins_url('/images/trash-svgrepo-com.svg', __FILE__),
            'check_svg' => plugins_url('/images/check-svgrepo-com.svg', __FILE__),
        ]
    );
}
add_action('wp_enqueue_scripts', 'easy_review_scripts');


/**
 * Security checks shared by the save, update and delete requests.
 * Stops with a JSON error unless the nonce is valid, the user may edit
 * posts, and the storage key is one this plugin creates.
 *
 * @return string The validated storage key.
 */
function easy_review_verify_request() {
    if (!check_ajax_referer('easy_review', 'nonce', false)) {
        wp_send_json_error('Your session expired. Reload the page and try again.', 403);
    }

    if (!current_user_can('edit_posts')) {
        wp_send_json_error('You do not have permission to change annotations.', 403);
    }

    $storage_key = isset($_POST['storage_key'])
        ? sanitize_text_field(wp_unslash($_POST['storage_key']))
        : '';

    // Only keys built in easy_review_scripts(), so this can't overwrite other site options.
    if (!preg_match('/^(page|archive|category|tag|global)_annotations_[A-Za-z0-9_-]+$/', $storage_key)) {
        wp_send_json_error('Invalid storage key', 400);
    }

    return $storage_key;
}

add_action('wp_ajax_save_annotation', 'easy_review_save_annotation');

function easy_review_save_annotation() {
    $storage_key = easy_review_verify_request();

    $annotation = easy_review_annotation_from_request();

    // Create a Wrike task if this department is set up for it.
    // A Wrike failure is reported back but doesn't stop the annotation saving.
    $page_url = isset($_POST['page_url']) ? esc_url_raw(wp_unslash($_POST['page_url'])) : '';
    $wrike_task = er_wrike_create_task_for_annotation($annotation, $page_url);
    $wrike_error = '';

    if (is_wp_error($wrike_task)) {
        $wrike_error = $wrike_task->get_error_message();
        error_log('Easy Review: Wrike task not created: ' . $wrike_error);
    } elseif (is_array($wrike_task)) {
        $annotation = easy_review_store_wrike_task($annotation, $wrike_task);
    }

    $annotations = get_option($storage_key, []);

    if (!is_array($annotations)) {
        $annotations = [];
    }

    $annotations[] = $annotation;

    update_option($storage_key, $annotations);

    wp_send_json_success([
        'annotation' => $annotation,
        'wrike_error' => $wrike_error,
    ]);
}

/**
 * Read and sanitize the annotation JSON posted by the browser.
 * Sends a JSON error and stops if it's missing or invalid.
 */
function easy_review_annotation_from_request() {
    $annotation = isset($_POST['annotation'])
        ? json_decode(stripslashes($_POST['annotation']), true)
        : null;

    if (!is_array($annotation)) {
        wp_send_json_error('Invalid annotation');
    }

    return [
        'id'   => isset($annotation['id']) ? sanitize_text_field($annotation['id']) : uniqid('er_', true),
        'text' => isset($annotation['text']) ? sanitize_text_field($annotation['text']) : '',
        'department' => isset($annotation['department']) ? sanitize_text_field($annotation['department']) : '',
        'selector' => isset($annotation['selector']) ? sanitize_text_field($annotation['selector']) : '',
        'fallbackSelector' => isset($annotation['fallbackSelector']) ? sanitize_text_field($annotation['fallbackSelector']) : '',
        // Where the element is, e.g. 'Header › "Services" menu › "Web Design" link'.
        'location' => isset($annotation['location']) ? mb_substr(sanitize_text_field($annotation['location']), 0, 300) : '',
        'offsetX'    => isset($annotation['offsetX']) ? floatval($annotation['offsetX']) : 0,
        'offsetY'    => isset($annotation['offsetY']) ? floatval($annotation['offsetY']) : 0,
        'offsetXPercent' => isset($annotation['offsetXPercent']) ? floatval($annotation['offsetXPercent']) : 0,
        'offsetYPercent' => isset($annotation['offsetYPercent']) ? floatval($annotation['offsetYPercent']) : 0,
        'pageX' => isset($annotation['pageX']) ? intval($annotation['pageX']) : 0,
        'pageY' => isset($annotation['pageY']) ? intval($annotation['pageY']) : 0,
        'dateCreated' => isset($annotation['dateCreated']) ? sanitize_text_field($annotation['dateCreated']) : '',
        'resolution' => isset($annotation['resolution']) ? sanitize_text_field($annotation['resolution']) : '',
        // Optional effort in whole minutes (up to 1000 hours), or '' when not set.
        'effortMinutes' => isset($annotation['effortMinutes']) && is_numeric($annotation['effortMinutes']) && $annotation['effortMinutes'] >= 1
            ? min((int) round($annotation['effortMinutes']), 60000)
            : '',
    ];
}

/**
 * Copy the Wrike task's id, link and assignee onto the annotation.
 * The assignee comes from Wrike's response, so it reflects what Wrike actually has.
 */
function easy_review_store_wrike_task(array $annotation, array $wrike_task) {
    $annotation['wrikeTaskId'] = sanitize_text_field($wrike_task['id'] ?? '');
    $annotation['wrikeTaskUrl'] = esc_url_raw($wrike_task['permalink'] ?? '');

    // Prefer the department's assignee, in case others were added to the task in Wrike.
    $responsibles = $wrike_task['responsibleIds'] ?? [];
    $target = er_wrike_target_for_department($annotation['department']);

    if ($target !== null && in_array($target['assignee_id'], $responsibles, true)) {
        $annotation['wrikeAssigneeId'] = $target['assignee_id'];
    } elseif (!empty($responsibles[0])) {
        $annotation['wrikeAssigneeId'] = sanitize_text_field($responsibles[0]);
    }

    return $annotation;
}

add_action('wp_ajax_update_annotation', 'easy_review_update_annotation');

/**
 * Replace an existing annotation (same id) and update its Wrike task,
 * so editing doesn't create a second task.
 */
function easy_review_update_annotation() {
    $storage_key = easy_review_verify_request();

    $annotation = easy_review_annotation_from_request();

    $annotations = get_option($storage_key, []);
    if (!is_array($annotations)) {
        $annotations = [];
    }

    $index = null;
    foreach ($annotations as $i => $stored) {
        if (($stored['id'] ?? '') === $annotation['id']) {
            $index = $i;
            break;
        }
    }

    if ($index === null) {
        wp_send_json_error('Annotation not found');
    }

    // The edit form doesn't send the Wrike fields, so carry them over from the stored copy.
    $stored = $annotations[$index];
    $annotation['wrikeTaskId'] = $stored['wrikeTaskId'] ?? '';
    $annotation['wrikeTaskUrl'] = $stored['wrikeTaskUrl'] ?? '';
    $annotation['wrikeAssigneeId'] = $stored['wrikeAssigneeId'] ?? '';

    // Annotations saved before assignees were stored: assume the task is with
    // the current assignee of the annotation's previous department.
    if ($annotation['wrikeTaskId'] !== '' && $annotation['wrikeAssigneeId'] === '') {
        $previous_target = er_wrike_target_for_department($stored['department'] ?? '');
        $annotation['wrikeAssigneeId'] = $previous_target['assignee_id'] ?? '';
    }

    $page_url = isset($_POST['page_url']) ? esc_url_raw(wp_unslash($_POST['page_url'])) : '';
    $wrike_error = '';

    if ($annotation['wrikeTaskId'] !== '') {
        $wrike_task = er_wrike_update_task_for_annotation($annotation, $page_url, $stored['effortMinutes'] ?? '');
    } else {
        // No task yet, e.g. the department was changed to one that creates tasks.
        $wrike_task = er_wrike_create_task_for_annotation($annotation, $page_url);
    }

    if (is_wp_error($wrike_task)) {
        $wrike_error = $wrike_task->get_error_message();
        error_log('Easy Review: Wrike task not updated: ' . $wrike_error);
    } elseif (is_array($wrike_task)) {
        $annotation = easy_review_store_wrike_task($annotation, $wrike_task);
    }

    $annotations[$index] = $annotation;
    update_option($storage_key, $annotations);

    wp_send_json_success([
        'annotation' => $annotation,
        'wrike_error' => $wrike_error,
    ]);
}

add_action('wp_ajax_complete_annotation', 'easy_review_complete_annotation');
add_action('wp_ajax_delete_annotation', 'easy_review_delete_annotation');

/** Remove the annotation and mark its Wrike task complete. */
function easy_review_complete_annotation() {
    easy_review_remove_annotation('er_wrike_complete_task', 'completed');
}

/** Remove the annotation and delete its Wrike task. */
function easy_review_delete_annotation() {
    easy_review_remove_annotation('er_wrike_delete_task', 'deleted');
}

/**
 * Remove an annotation from storage and run $wrike_action on its Wrike task.
 * A Wrike failure is reported back but doesn't stop the removal.
 *
 * @param callable $wrike_action Takes a Wrike task id, returns array|WP_Error.
 * @param string   $verb         For the error log, e.g. "completed".
 */
function easy_review_remove_annotation(callable $wrike_action, string $verb) {
    $storage_key = easy_review_verify_request();

    $annotation_id = isset($_POST['annotation_id'])
        ? sanitize_text_field(wp_unslash($_POST['annotation_id']))
        : '';

    if ($annotation_id === '') {
        wp_send_json_error('Missing annotation id');
    }

    $annotations = get_option($storage_key, []);

    if (!is_array($annotations)) {
        $annotations = [];
    }

    $wrike_error = '';
    foreach ($annotations as $annotation) {
        if (($annotation['id'] ?? '') === $annotation_id && !empty($annotation['wrikeTaskId'])) {
            $result = $wrike_action($annotation['wrikeTaskId']);
            if (is_wp_error($result)) {
                $wrike_error = $result->get_error_message();
                error_log("Easy Review: Wrike task not {$verb}: " . $wrike_error);
            }
        }
    }

    $annotations = array_filter($annotations, function($annotation) use ($annotation_id) {
        return ($annotation['id'] ?? '') !== $annotation_id;
    });

    update_option($storage_key, array_values($annotations));

    wp_send_json_success([
        'wrike_error' => $wrike_error,
    ]);
}

// Create plugin settings page
add_action('admin_menu', 'easy_review_add_settings_page');

function easy_review_add_settings_page() {
    add_options_page(
        'Easy Review Settings',
        'Easy Review',
        'manage_options',
        'easy-review-settings',
        'easy_review_render_settings_page'
    );
}

function easy_review_render_settings_page() {
    ?>
    <div class="wrap">
        <h1>Easy Review Settings</h1>

        <form method="post" action="options.php">
            <?php
                settings_fields('easy_review_settings_group');
                do_settings_sections('easy-review-settings');
                submit_button();
            ?>
        </form>
    </div>
    <?php
}

add_action('admin_init', 'easy_review_register_settings');

function easy_review_register_settings() {
    register_setting(
        'easy_review_settings_group',
        'easy_review_options'
    );

    add_settings_section(
        'easy_review_main_section',
        'General Settings',
        null,
        'easy-review-settings'
    );

    add_settings_field(
        'enable_frontend_reviews',
        'Enable Frontend Reviews',
        'easy_review_enable_frontend_reviews_field',
        'easy-review-settings',
        'easy_review_main_section'
    );

    add_settings_field(
        'copy_review_color',
        'Copy Review Color',
        'easy_review_copy_color_field',
        'easy-review-settings',
        'easy_review_main_section'
    );

    add_settings_field(
        'design_review_color',
        'Design Review Color',
        'easy_review_design_color_field',
        'easy-review-settings',
        'easy_review_main_section'
    );

    add_settings_field(
        'development_review_color',
        'Development Review Color',
        'easy_review_development_color_field',
        'easy-review-settings',
        'easy_review_main_section'
    );

    add_settings_field(
        'general_review_color',
        'General Review Color',
        'easy_review_general_color_field',
        'easy-review-settings',
        'easy_review_main_section'
    );
}

function easy_review_enable_frontend_reviews_field() {
    $options = get_option('easy_review_options');
    $checked = isset($options['enable_frontend_reviews']) ? $options['enable_frontend_reviews'] : '';

    ?>
    <label>
        <input
            type="checkbox"
            name="easy_review_options[enable_frontend_reviews]"
            value="1"
            <?php checked($checked, '1'); ?>
        >
        Enable Easy Review on the frontend
    </label>
    <?php
}

function easy_review_copy_color_field() {
    $options = get_option('easy_review_options');
    $color = isset($options['copy_review_color']) ? $options['copy_review_color'] : '#0000ff';
    ?>
    <input
        type="color"
        name="easy_review_options[copy_review_color]"
        value="<?php echo esc_attr($color); ?>"
    >
    <?php
}

function easy_review_design_color_field() {
    $options = get_option('easy_review_options');
    $color = isset($options['design_review_color']) ? $options['design_review_color'] : '#ff0000';
    ?>
    <input
        type="color"
        name="easy_review_options[design_review_color]"
        value="<?php echo esc_attr($color); ?>"
    >
    <?php
}

function easy_review_development_color_field() {
    $options = get_option('easy_review_options');
    $color = isset($options['development_review_color']) ? $options['development_review_color'] : '#00ff00';
    ?>
    <input
        type="color"
        name="easy_review_options[development_review_color]"
        value="<?php echo esc_attr($color); ?>"
    >
    <?php
}
function easy_review_general_color_field() {
    $options = get_option('easy_review_options');
    $color = isset($options['general_review_color']) ? $options['general_review_color'] : '#808080';
    ?>
    <input
        type="color"
        name="easy_review_options[general_review_color]"
        value="<?php echo esc_attr($color); ?>"
    >
    <?php
}

// Create indicator
// add_action( 'wp_footer', 'review_anchor_link' );

// function review_anchor_link() {
//     echo '<div id="review_anchor_link" class="er_review_indicator">EZ Review On</div>';
// }

// Create annotation list
// wp_body_open isn't called by every theme, so fall back to wp_footer
add_action( 'wp_body_open', 'annotation_list' );
add_action( 'wp_footer', 'annotation_list' );

function annotation_list() {
    static $rendered = false;
    if ( $rendered ) {
        return;
    }
    $rendered = true;

    echo '<div class="er_annotation_list">';
    echo '<div class="er_annotation_list_toggle list-closed" style="background-image: url(' . plugins_url('/images/annotate-svgrepo-com.svg', __FILE__) . ');"></div>';
    echo '<h2>Annotation List</h2>';
    echo '<div class="er_annotation_list_items">';
    echo '</div>';
    echo '</div>';
}

// Create admin bar toggle button
add_action('admin_bar_menu', 'ez_review_admin_toggle', 999);

function ez_review_admin_toggle($wp_admin_bar) {

    $wp_admin_bar->add_node([
        'id'    => 'ez_review_admin_toggle',
        'title' => 'Easy Review',
        'href'  => "#",
        'meta'  => [
            'title' => __('Start/Stop Easy Review'),
            'class' => 'ez_review_admin_btn'
        ]
    ]);

    $wp_admin_bar->add_node([
        'id'     => 'ez_review_copy',
        'parent' => 'ez_review_admin_toggle',
        'title'  => 'Copy Review',
        'href'   => '#',
        'meta'   => [
            'class' => 'ez-review-department-option'
        ]
    ]);

    $wp_admin_bar->add_node([
        'id'     => 'ez_review_design',
        'parent' => 'ez_review_admin_toggle',
        'title'  => 'Design Review',
        'href'   => '#',
        'meta'   => [
            'class' => 'ez-review-department-option'
        ]
    ]);

    $wp_admin_bar->add_node([
        'id'     => 'ez_review_development',
        'parent' => 'ez_review_admin_toggle',
        'title'  => 'Development Review',
        'href'   => '#',
        'meta'   => [
            'class' => 'ez-review-department-option'
        ]
    ]);

    $wp_admin_bar->add_node([
        'id'     => 'ez_review_settings',
        'parent' => 'ez_review_admin_toggle',
        'title'  => 'Settings',
        'href'   => admin_url('options-general.php?page=easy-review-settings'),
        'meta'   => [
            'class' => 'ez-review-settings-option'
        ]
    ]);
}

require_once plugin_dir_path(__FILE__) . 'wrike-task.php';