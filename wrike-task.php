<?php
/**
 * Create and assign a Wrike task from a comment.
 *
 * Define in wp-config.php (never commit the token to the repo):
 *   define('WRIKE_TOKEN', 'your-permanent-token');
 *   define('WRIKE_HOST', 'www.wrike.com'); // or app-eu.wrike.com / app-us2.wrike.com
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Add a "Wrike" section to the Easy Review settings page.
 * Values are stored in the same easy_review_options array as the colors.
 */
add_action('admin_init', 'er_wrike_register_settings');

function er_wrike_register_settings()
{
    add_settings_section(
        'easy_review_wrike_section',
        'Wrike',
        function () {
            echo '<p>Annotations in a department with an assignee create a Wrike task; leave an assignee blank to skip that department. Use Wrike API IDs, not the numbers in Wrike URLs.</p>';
        },
        'easy-review-settings'
    );

    $fields = [
        'wrike_folder_id'               => 'Wrike Folder/Project ID',
        'wrike_copy_assignee_id'        => 'Copy Assignee ID',
        'wrike_design_assignee_id'      => 'Design Assignee ID',
        'wrike_development_assignee_id' => 'Development Assignee ID',
        'wrike_general_assignee_id'     => 'General Assignee ID',
    ];

    foreach ($fields as $key => $label) {
        add_settings_field(
            $key,
            $label,
            'er_wrike_text_field',
            'easy-review-settings',
            'easy_review_wrike_section',
            ['key' => $key]
        );
    }
}

function er_wrike_text_field(array $args)
{
    $options = get_option('easy_review_options');
    $value   = $options[$args['key']] ?? '';
    printf(
        '<input type="text" class="regular-text" name="easy_review_options[%s]" value="%s">',
        esc_attr($args['key']),
        esc_attr($value)
    );
}

/**
 * Wrike folder and assignee for a department.
 *
 * @return array{folder_id: string, assignee_id: string}|null Null if this
 *         department isn't set up to create Wrike tasks.
 */
function er_wrike_target_for_department(string $department)
{
    $options     = get_option('easy_review_options');
    $folder_id   = trim($options['wrike_folder_id'] ?? '');
    $assignee_id = trim($options["wrike_{$department}_assignee_id"] ?? '');

    if ($folder_id === '' || $assignee_id === '') {
        return null;
    }

    return ['folder_id' => $folder_id, 'assignee_id' => $assignee_id];
}

/**
 * Create a Wrike task for a saved annotation, if its department is set up.
 *
 * @param array  $annotation The sanitized annotation.
 * @param string $page_url   The page the annotation was left on.
 *
 * @return array|WP_Error|null The new task, an error, or null if this
 *         department doesn't create Wrike tasks.
 */
function er_wrike_create_task_for_annotation(array $annotation, string $page_url)
{
    $target = er_wrike_target_for_department($annotation['department']);
    if ($target === null) {
        return null;
    }

    $extra = [];
    if (!empty($annotation['effortMinutes'])) {
        $extra['effortAllocation'] = er_wrike_effort_allocation($annotation['effortMinutes']);
    }

    return er_wrike_create_task_from_comment(
        er_wrike_annotation_description($annotation, $page_url),
        $target['folder_id'],
        $target['assignee_id'],
        er_wrike_annotation_title($annotation),
        $extra
    );
}

/**
 * Wrike's effortAllocation parameter (total effort in minutes),
 * or mode "None" to clear it.
 *
 * @param int|string $minutes Effort in minutes, or '' for none.
 */
function er_wrike_effort_allocation($minutes): string
{
    if (empty($minutes)) {
        return wp_json_encode(['mode' => 'None']);
    }

    return wp_json_encode([
        'mode'        => 'Basic',
        'totalEffort' => (int) $minutes,
    ]);
}

/** 90 -> "1h 30m", 10 -> "10m", 120 -> "2h". Matches formatEffort() in the JS. */
function er_wrike_format_effort(int $minutes): string
{
    $hours = intdiv($minutes, 60);
    $mins  = $minutes % 60;

    return trim(($hours ? "{$hours}h " : '') . ($mins ? "{$mins}m" : ''));
}

/**
 * Update the title and description of an annotation's existing Wrike task,
 * and reassign it if its department's assignee differs from the current one
 * (e.g. the annotation was moved from Design to Copy).
 *
 * @param array  $annotation Sanitized annotation with a non-empty wrikeTaskId.
 *                           wrikeAssigneeId is who the task is assigned to now.
 * @param string       $page_url        The page the annotation was left on.
 * @param int|string   $previous_effort The effort before this edit, in minutes.
 *
 * @return array|WP_Error The updated task, or an error.
 */
function er_wrike_update_task_for_annotation(array $annotation, string $page_url, $previous_effort = '')
{
    $params = [
        'title'       => er_wrike_annotation_title($annotation),
        'description' => er_wrike_description_html(er_wrike_annotation_description($annotation, $page_url)),
    ];

    // Only send effort when it changed, so an effort set directly in Wrike
    // isn't wiped by an unrelated text edit.
    $effort = $annotation['effortMinutes'] ?? '';
    if ((string) $effort !== (string) $previous_effort) {
        $params['effortAllocation'] = er_wrike_effort_allocation($effort);
    }

    // If the new department has no assignee set, leave the task with whoever has it.
    $target  = er_wrike_target_for_department($annotation['department']);
    $current = $annotation['wrikeAssigneeId'] ?? '';

    if ($target !== null && $target['assignee_id'] !== $current) {
        $params['addResponsibles'] = wp_json_encode([$target['assignee_id']]);
        if ($current !== '') {
            $params['removeResponsibles'] = wp_json_encode([$current]);
        }
    }

    $data = er_wrike_request('PUT', '/tasks/' . rawurlencode($annotation['wrikeTaskId']), $params);

    if (is_wp_error($data)) {
        return $data;
    }

    return $data[0] ?? new WP_Error('wrike_api', 'Wrike returned no task.');
}

/**
 * Mark a Wrike task complete. Wrike moves it to the first status in the
 * workflow's "Completed" group.
 *
 * @return array|WP_Error The updated task, or an error.
 */
function er_wrike_complete_task(string $task_id)
{
    $data = er_wrike_request('PUT', '/tasks/' . rawurlencode($task_id), [
        'status' => 'Completed',
    ]);

    if (is_wp_error($data)) {
        return $data;
    }

    return $data[0] ?? new WP_Error('wrike_api', 'Wrike returned no task.');
}

/**
 * Delete a Wrike task. Wrike moves it to the Recycle Bin, where it can
 * still be restored.
 *
 * @return array|WP_Error The deleted task, or an error.
 */
function er_wrike_delete_task(string $task_id)
{
    $data = er_wrike_request('DELETE', '/tasks/' . rawurlencode($task_id));

    if (is_wp_error($data)) {
        return $data;
    }

    return $data[0] ?? new WP_Error('wrike_api', 'Wrike returned no task.');
}

/**
 * Plain text to Wrike description HTML: escape it first, then make URLs
 * clickable and keep line breaks.
 */
function er_wrike_description_html(string $text): string
{
    return nl2br(make_clickable(esc_html($text)));
}

/**
 * e.g. "Acme Co Development Page Review". The note itself is in the description.
 */
function er_wrike_annotation_title(array $annotation): string
{
    // The site name is stored HTML-encoded ("&amp;"), but Wrike titles are plain text.
    $site_name = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);

    return trim($site_name . ' ' . ucfirst($annotation['department']) . ' Page Review');
}

/**
 * Plain-text task description. Callers escape it and convert line breaks.
 */
function er_wrike_annotation_description(array $annotation, string $page_url): string
{
    return $annotation['text'] . "\n\n"
        . 'Page: ' . $page_url . "\n"
        . (!empty($annotation['location']) ? 'Location: ' . $annotation['location'] . "\n" : '')
        . 'Department: ' . ucfirst($annotation['department']) . "\n"
        . (!empty($annotation['effortMinutes']) ? 'Effort: ' . er_wrike_format_effort((int) $annotation['effortMinutes']) . "\n" : '')
        . 'Screen size: ' . $annotation['resolution'] . "\n"
        . 'Left on: ' . $annotation['dateCreated'];
}

/**
 * Send one request to the Wrike API.
 *
 * @return array|WP_Error The response "data" array, or an error.
 */
function er_wrike_request(string $method, string $path, array $params = [])
{
    if (!defined('WRIKE_TOKEN')) {
        return new WP_Error('wrike_config', 'WRIKE_TOKEN is not defined.');
    }

    $host = defined('WRIKE_HOST') ? WRIKE_HOST : 'www.wrike.com';
    $url  = "https://{$host}/api/v4{$path}";
    $args = [
        'method'  => $method,
        'timeout' => 15,
        'headers' => ['Authorization' => 'Bearer ' . WRIKE_TOKEN],
    ];

    if ($method === 'GET') {
        $url = add_query_arg(urlencode_deep($params), $url);
    } else {
        $args['body'] = $params; // Sent form-encoded.
    }

    $response = wp_remote_request($url, $args);
    if (is_wp_error($response)) {
        return $response;
    }

    $code = wp_remote_retrieve_response_code($response);
    $json = json_decode(wp_remote_retrieve_body($response), true);

    if ($code !== 200 || !isset($json['data'])) {
        $message = $json['errorDescription'] ?? "Wrike returned HTTP {$code}.";
        return new WP_Error('wrike_api', $message, ['status' => $code]);
    }

    return $json['data'];
}

/**
 * Create a task whose description is the comment, assigned to one user.
 *
 * @param string $comment     Plain text comment.
 * @param string $folder_id   API ID of the folder or project.
 * @param string $assignee_id API ID of the Wrike user.
 * @param string $title       Optional; built from the comment if empty.
 * @param array  $extra       Optional extra Wrike task parameters (e.g. effortAllocation).
 *
 * @return array|WP_Error The new task (includes "id" and "permalink"), or an error.
 */
function er_wrike_create_task_from_comment(
    string $comment,
    string $folder_id,
    string $assignee_id,
    string $title = '',
    array $extra = []
) {
    $comment = trim($comment);
    if ($comment === '') {
        return new WP_Error('wrike_empty', 'The comment is empty.');
    }

    if ($title === '') {
        $title = 'New comment: ' . wp_trim_words($comment, 8, '...');
    }

    $data = er_wrike_request('POST', '/folders/' . rawurlencode($folder_id) . '/tasks', array_merge($extra, [
        'title'        => $title,
        'description'  => er_wrike_description_html($comment),
        // Array parameters are sent as JSON text.
        'responsibles' => wp_json_encode([$assignee_id]),
    ]));

    if (is_wp_error($data)) {
        return $data;
    }

    return $data[0] ?? new WP_Error('wrike_api', 'Wrike returned no task.');
}
