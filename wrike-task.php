<?php
/**
 * Create and assign a Wrike task from a comment.
 *
 * The Wrike API token is entered on Settings > Easy Review and stored
 * encrypted in the database. Alternatively, define it in wp-config.php,
 * which takes priority over the settings field:
 *   define('WRIKE_TOKEN', 'your-permanent-token');
 *   define('WRIKE_HOST', 'app-eu.wrike.com'); // optional, default www.wrike.com
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The Wrike settings fields: folder plus one assignee per department.
 * Keys are stored in the easy_review_options array alongside the colors.
 *
 * @return array<string, array{label: string, type: string}>
 */
function er_wrike_setting_fields(): array
{
    return [
        'wrike_folder_id'               => ['label' => 'Wrike Folder or Project', 'type' => 'folder'],
        'wrike_copy_assignee_id'        => ['label' => 'Copy Assignee',           'type' => 'person'],
        'wrike_design_assignee_id'      => ['label' => 'Design Assignee',         'type' => 'person'],
        'wrike_development_assignee_id' => ['label' => 'Development Assignee',    'type' => 'person'],
        'wrike_general_assignee_id'     => ['label' => 'General Assignee',        'type' => 'person'],
    ];
}

/**
 * Add a "Wrike" section to the Easy Review settings page.
 */
add_action('admin_init', 'er_wrike_register_settings');

function er_wrike_register_settings()
{
    add_settings_section(
        'easy_review_wrike_section',
        'Wrike',
        'er_wrike_settings_section_intro',
        'easy-review-settings'
    );

    add_settings_field(
        'wrike_token',
        'Wrike API Token',
        'er_wrike_token_field',
        'easy-review-settings',
        'easy_review_wrike_section',
        ['label_for' => 'wrike_token_new']
    );

    foreach (er_wrike_setting_fields() as $key => $field) {
        add_settings_field(
            $key,
            $field['label'],
            'er_wrike_text_field',
            'easy-review-settings',
            'easy_review_wrike_section',
            ['key' => $key, 'type' => $field['type'], 'label_for' => $key]
        );
    }
}

function er_wrike_settings_section_intro()
{
    echo '<p>Annotations in a department with an assignee create a Wrike task. Leave an assignee blank to skip that department.</p>';
    echo '<p>For people, type their name or Wrike email. For the folder, type its name or paste its Wrike link. '
        . 'API IDs work too. Names are matched in Wrike when you save.</p>';

    $credentials = er_wrike_credentials();
    if (is_wp_error($credentials)) {
        printf(
            '<div class="notice notice-warning inline"><p>%s Then save, and fill in the rest.</p></div>',
            esc_html($credentials->get_error_message())
        );
        return;
    }

    // Suggestions while typing. If Wrike can't be reached, the fields still work as plain text.
    $people  = er_wrike_get_people();
    $folders = er_wrike_get_folders();

    if (is_wp_error($people) || is_wp_error($folders)) {
        $error = is_wp_error($people) ? $people : $folders;
        printf(
            '<div class="notice notice-warning inline"><p>Couldn\'t load names from Wrike for suggestions: %s</p></div>',
            esc_html($error->get_error_message())
        );
        return;
    }

    echo '<datalist id="er-wrike-people">';
    foreach ($people as $person) {
        printf('<option value="%s">%s</option>', esc_attr($person['name']), esc_html($person['email']));
    }
    echo '</datalist>';

    echo '<datalist id="er-wrike-folders">';
    foreach (array_unique(array_column($folders, 'title')) as $title) {
        printf('<option value="%s"></option>', esc_attr($title));
    }
    echo '</datalist>';
}

function er_wrike_text_field(array $args)
{
    $options  = get_option('easy_review_options');
    $value    = $options[$args['key']] ?? '';
    $resolved = $options['wrike_resolved'][$args['key']] ?? null;

    printf(
        '<input type="text" class="regular-text" id="%1$s" name="easy_review_options[%1$s]" value="%2$s" list="%3$s" autocomplete="off" placeholder="%4$s">',
        esc_attr($args['key']),
        esc_attr($value),
        $args['type'] === 'folder' ? 'er-wrike-folders' : 'er-wrike-people',
        $args['type'] === 'folder' ? 'Folder name or Wrike link' : 'Name or Wrike email'
    );

    // What the saved value matched in Wrike.
    if (trim($value) === '') {
        return;
    }

    if ($resolved === null) {
        echo '<p class="description">Saved before name matching was added. Save again to check it against Wrike.</p>';
    } elseif ($resolved['error'] !== '') {
        printf('<p class="description" style="color:#d63638;">&#10007; %s</p>', esc_html($resolved['error']));
    } else {
        printf(
            '<p class="description" style="color:#008a20;">&#10003; %s &middot; <code>%s</code></p>',
            esc_html($resolved['label']),
            esc_html($resolved['id'])
        );
    }
}

/**
 * When the settings are saved, match each Wrike field to an API ID and store
 * the result in wrike_resolved, keeping what was typed for display.
 * Unchanged fields that already matched aren't looked up again.
 */
add_filter('pre_update_option_easy_review_options', 'er_wrike_resolve_settings', 10, 2);

function er_wrike_resolve_settings($value, $old_value)
{
    if (!is_array($value)) {
        return $value;
    }

    $old_value    = is_array($old_value) ? $old_value : [];
    $old_resolved = $old_value['wrike_resolved'] ?? [];
    $resolved     = [];
    $any_failed   = false;
    // Fetch fresh lists from Wrike once per save (per type), then reuse them.
    $fresh        = ['folder' => true, 'person' => true];

    foreach (er_wrike_setting_fields() as $key => $field) {
        $input       = trim(sanitize_text_field($value[$key] ?? ''));
        $value[$key] = $input;

        if ($input === '') {
            continue;
        }

        if (!er_wrike_token_changed() && ($old_value[$key] ?? null) === $input && !empty($old_resolved[$key]['id'])) {
            $resolved[$key] = $old_resolved[$key];
            continue;
        }

        $type  = $field['type'];
        $match = $type === 'folder'
            ? er_wrike_resolve_folder($input, $fresh[$type])
            : er_wrike_resolve_person($input, $fresh[$type]);
        $fresh[$type] = false;

        if (is_wp_error($match)) {
            $resolved[$key] = ['id' => '', 'label' => '', 'error' => $match->get_error_message()];
            $any_failed     = true;
        } else {
            $resolved[$key] = ['id' => $match['id'], 'label' => $match['label'], 'error' => ''];
        }
    }

    $value['wrike_resolved'] = $resolved;

    if ($any_failed) {
        add_settings_error(
            'easy_review_options',
            'er_wrike_unmatched',
            'Some Wrike fields couldn\'t be matched, so those departments won\'t create tasks. See the messages under each field.'
        );
    }

    return $value;
}

/**
 * Match a person by API ID, Wrike email, full name, or a first name only one person has.
 *
 * @return array{id: string, label: string}|WP_Error
 */
function er_wrike_resolve_person(string $input, bool $fresh = false)
{
    $people = er_wrike_get_people($fresh);
    if (is_wp_error($people)) {
        return er_wrike_lookup_failed($people);
    }

    $needle = er_wrike_normalize($input);
    $match  = static function (callable $test) use ($people) {
        return array_values(array_filter($people, $test));
    };

    $found = $match(function ($p) use ($input) { return $p['id'] === $input; });
    if (!$found) {
        $found = $match(function ($p) use ($needle) { return $p['email'] !== '' && er_wrike_normalize($p['email']) === $needle; });
    }
    if (!$found) {
        $found = $match(function ($p) use ($needle) { return er_wrike_normalize($p['name']) === $needle; });
    }
    if (!$found) {
        $found = $match(function ($p) use ($needle) { return er_wrike_normalize($p['first_name']) === $needle; });
    }

    if (count($found) === 1) {
        return ['id' => $found[0]['id'], 'label' => $found[0]['name']];
    }

    if (count($found) > 1) {
        return new WP_Error('wrike_ambiguous', sprintf(
            '%d people in Wrike match "%s" (%s). Use their full name or Wrike email.',
            count($found),
            $input,
            implode(', ', array_column(array_slice($found, 0, 5), 'name'))
        ));
    }

    return new WP_Error('wrike_not_found', sprintf(
        'No one in Wrike matches "%s". Check the spelling, or use their Wrike email.',
        $input
    ));
}

/**
 * Match a folder or project by API ID, Wrike link (or its number), or exact name.
 *
 * @return array{id: string, label: string}|WP_Error
 */
function er_wrike_resolve_folder(string $input, bool $fresh = false)
{
    $folders = er_wrike_get_folders($fresh);
    if (is_wp_error($folders)) {
        return er_wrike_lookup_failed($folders);
    }

    $by_id = array_column($folders, null, 'id');

    if (isset($by_id[$input])) {
        return ['id' => $input, 'label' => $by_id[$input]['title']];
    }

    // A Wrike link (open.htm?id=123..., #/folder/123...) or just the number from one.
    if (preg_match('~(?:[?&#]id=|/folder/|^)(\d{6,})~', $input, $m)) {
        $converted = er_wrike_request('GET', '/ids', ['ids' => '[' . $m[1] . ']', 'type' => 'ApiV2Folder']);
        $api_id    = is_wp_error($converted) ? '' : ($converted[0]['id'] ?? '');

        if ($api_id !== '' && isset($by_id[$api_id])) {
            return ['id' => $api_id, 'label' => $by_id[$api_id]['title']];
        }

        return new WP_Error('wrike_not_found', 'That Wrike link doesn\'t point to a folder or project this token can see.');
    }

    $needle = er_wrike_normalize($input);
    $found  = array_values(array_filter($folders, function ($f) use ($needle) { return er_wrike_normalize($f['title']) === $needle; }));

    if (count($found) === 1) {
        return ['id' => $found[0]['id'], 'label' => $found[0]['title']];
    }

    if (count($found) > 1) {
        return new WP_Error('wrike_ambiguous', sprintf(
            '%d folders in Wrike are named "%s". Paste the right folder\'s Wrike link instead.',
            count($found),
            $input
        ));
    }

    return new WP_Error('wrike_not_found', sprintf(
        'No folder or project in Wrike is named "%s". Check the spelling, or paste the folder\'s Wrike link.',
        $input
    ));
}

/**
 * Everyone in the Wrike account (no groups, no deleted users).
 * Cached for 10 minutes; $fresh skips the cache.
 *
 * @return array<int, array{id: string, name: string, first_name: string, email: string}>|WP_Error
 */
function er_wrike_get_people(bool $fresh = false)
{
    $cached = $fresh ? false : get_transient('er_wrike_people');
    if (is_array($cached)) {
        return $cached;
    }

    $contacts = er_wrike_request('GET', '/contacts');
    if (is_wp_error($contacts)) {
        return $contacts;
    }

    $people = [];
    foreach ($contacts as $contact) {
        if (($contact['type'] ?? '') !== 'Person' || !empty($contact['deleted'])) {
            continue;
        }

        $first = trim($contact['firstName'] ?? '');
        $people[] = [
            'id'         => $contact['id'],
            'name'       => trim($first . ' ' . ($contact['lastName'] ?? '')),
            'first_name' => $first,
            'email'      => $contact['profiles'][0]['email'] ?? '',
        ];
    }

    set_transient('er_wrike_people', $people, 10 * MINUTE_IN_SECONDS);
    return $people;
}

/**
 * Every folder and project the token can see (not the Recycle Bin).
 * Cached for 10 minutes; $fresh skips the cache.
 *
 * @return array<int, array{id: string, title: string}>|WP_Error
 */
function er_wrike_get_folders(bool $fresh = false)
{
    $cached = $fresh ? false : get_transient('er_wrike_folders');
    if (is_array($cached)) {
        return $cached;
    }

    $data = er_wrike_request('GET', '/folders');
    if (is_wp_error($data)) {
        return $data;
    }

    $folders = [];
    foreach ($data as $folder) {
        if (($folder['scope'] ?? '') !== 'WsFolder') {
            continue;
        }
        $folders[] = ['id' => $folder['id'], 'title' => $folder['title'] ?? ''];
    }

    set_transient('er_wrike_folders', $folders, 10 * MINUTE_IN_SECONDS);
    return $folders;
}

function er_wrike_lookup_failed(WP_Error $error): WP_Error
{
    return new WP_Error('wrike_lookup', 'Couldn\'t check this against Wrike: ' . $error->get_error_message());
}

/** Lowercase, single-spaced, trimmed, for forgiving name comparisons. */
function er_wrike_normalize(string $text): string
{
    return strtolower(trim(preg_replace('/\s+/', ' ', $text)));
}

/**
 * The API ID behind a Wrike settings field.
 * Values saved before name matching existed have no wrike_resolved entry;
 * those were always API IDs, so they're used as they are.
 */
function er_wrike_setting_id(array $options, string $key): string
{
    $input = trim($options[$key] ?? '');
    if ($input === '') {
        return '';
    }

    $resolved = $options['wrike_resolved'][$key] ?? null;
    return $resolved === null ? $input : $resolved['id'];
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
    $options     = is_array($options) ? $options : [];
    $folder_id   = er_wrike_setting_id($options, 'wrike_folder_id');
    $assignee_id = er_wrike_setting_id($options, "wrike_{$department}_assignee_id");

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

/*
 * ---------------------------------------------------------------------------
 * API token: entered on the settings page, stored encrypted.
 * ---------------------------------------------------------------------------
 */

/** Wrike's data centres. The token only works on its own one. */
function er_wrike_hosts(): array
{
    return ['www.wrike.com', 'app-eu.wrike.com', 'app-us2.wrike.com'];
}

/**
 * The token and host to call Wrike with: WRIKE_TOKEN in wp-config.php if
 * defined, otherwise the token saved on the settings page.
 *
 * @return array{token: string, host: string, source: string}|WP_Error
 */
function er_wrike_credentials()
{
    if (defined('WRIKE_TOKEN') && WRIKE_TOKEN !== '') {
        return [
            'token'  => WRIKE_TOKEN,
            'host'   => defined('WRIKE_HOST') ? WRIKE_HOST : 'www.wrike.com',
            'source' => 'config',
        ];
    }

    $auth = get_option('easy_review_wrike_auth');
    if (!is_array($auth) || empty($auth['token'])) {
        return new WP_Error('wrike_no_token', 'No Wrike API token is set. Add one under Settings > Easy Review.');
    }

    $token = er_wrike_decrypt($auth['token']);
    if ($token === null) {
        return new WP_Error(
            'wrike_token_unreadable',
            'The saved Wrike API token can\'t be read, usually because this site\'s security keys in wp-config.php changed. Enter the token again under Settings > Easy Review.'
        );
    }

    return ['token' => $token, 'host' => $auth['host'] ?? 'www.wrike.com', 'source' => 'settings'];
}

function er_wrike_token_field()
{
    if (defined('WRIKE_TOKEN')) {
        echo '<p>Set in <code>wp-config.php</code> (<code>WRIKE_TOKEN</code>), which takes priority over this field.</p>';
        return;
    }

    $auth  = get_option('easy_review_wrike_auth');
    $saved = is_array($auth) && !empty($auth['token']);

    if ($saved) {
        $credentials = er_wrike_credentials();

        if (is_wp_error($credentials)) {
            printf('<p style="color:#d63638;">&#10007; %s</p>', esc_html($credentials->get_error_message()));
        } else {
            printf(
                '<p style="color:#008a20;">&#10003; Connected as %s on %s &middot; token ending &hellip;%s</p>',
                esc_html($auth['user'] !== '' ? $auth['user'] : 'Wrike user'),
                esc_html($auth['host']),
                esc_html($auth['last4'])
            );
        }
    }

    // The saved token is never printed back into the page.
    printf(
        '<input type="password" class="regular-text" id="wrike_token_new" name="easy_review_options[wrike_token_new]" value="" autocomplete="new-password" spellcheck="false" placeholder="%s">',
        $saved ? 'Paste a new token to replace it' : 'Paste your Wrike permanent access token'
    );

    if ($saved) {
        echo '<p><label><input type="checkbox" name="easy_review_options[wrike_token_remove]" value="1"> Remove the saved token</label></p>';
    }

    echo '<p class="description">In Wrike: click your profile picture &rarr; Apps &amp; Integrations &rarr; API. '
        . 'Create an app, then under &ldquo;Permanent access token&rdquo; click Create token. '
        . 'Tasks are created as the person whose token this is.</p>';
}

/**
 * On save: test a newly entered token, find its data centre, and store it
 * encrypted in its own option (not in easy_review_options, so it's never sent
 * back to the browser). Runs before the name matching in er_wrike_resolve_settings().
 */
add_filter('pre_update_option_easy_review_options', 'er_wrike_save_token', 5, 2);

function er_wrike_save_token($value, $old_value)
{
    if (!is_array($value)) {
        return $value;
    }

    $new_token = trim($value['wrike_token_new'] ?? '');
    $remove    = !empty($value['wrike_token_remove']);
    unset($value['wrike_token_new'], $value['wrike_token_remove']);

    if (defined('WRIKE_TOKEN')) {
        return $value;
    }

    if ($new_token !== '') {
        $found = er_wrike_detect_host($new_token);

        if (is_wp_error($found)) {
            add_settings_error(
                'easy_review_options',
                'er_wrike_token_rejected',
                'Wrike didn\'t accept that API token (' . $found->get_error_message() . '). Nothing was changed; check the token and try again.'
            );
            return $value;
        }

        update_option('easy_review_wrike_auth', [
            'token' => er_wrike_encrypt($new_token),
            'host'  => $found['host'],
            'user'  => $found['name'],
            'last4' => substr($new_token, -4),
        ], false);

        er_wrike_clear_cache();
        er_wrike_token_changed(true);
    } elseif ($remove) {
        delete_option('easy_review_wrike_auth');
        er_wrike_clear_cache();
        er_wrike_token_changed(true);
    }

    return $value;
}

/**
 * Try the token on each data centre and return the one that accepts it,
 * with the name of the person it belongs to.
 *
 * @return array{host: string, name: string}|WP_Error
 */
function er_wrike_detect_host(string $token)
{
    $error = null;

    foreach (er_wrike_hosts() as $host) {
        $me = er_wrike_request('GET', '/contacts', ['me' => 'true'], ['token' => $token, 'host' => $host]);

        if (!is_wp_error($me)) {
            $person = $me[0] ?? [];
            return [
                'host' => $host,
                'name' => trim(($person['firstName'] ?? '') . ' ' . ($person['lastName'] ?? '')),
            ];
        }

        $error = $me;

        // A connection problem (rather than Wrike refusing the token) won't be
        // fixed by trying another data centre.
        if ($me->get_error_code() !== 'wrike_api') {
            break;
        }
    }

    return $error;
}

/** Whether the token was added, replaced or removed during this request. */
function er_wrike_token_changed(bool $set = false): bool
{
    static $changed = false;
    if ($set) {
        $changed = true;
    }
    return $changed;
}

/** Forget cached people and folders, e.g. after switching to another Wrike account. */
function er_wrike_clear_cache()
{
    delete_transient('er_wrike_people');
    delete_transient('er_wrike_folders');
}

/**
 * Encryption key derived from the site's own secret keys in wp-config.php,
 * so a copy of the database alone can't be used to read the token.
 */
function er_wrike_encryption_key(): string
{
    return hash('sha256', wp_salt('auth') . '|easy-review-wrike-token', true);
}

function er_wrike_encrypt(string $plain): string
{
    if (!function_exists('openssl_encrypt')) {
        // Rare: hosts without OpenSSL. Stored obscured, not encrypted.
        return 'plain:' . base64_encode($plain);
    }

    $iv     = random_bytes(12);
    $tag    = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', er_wrike_encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);

    return 'v1:' . base64_encode($iv . $tag . $cipher);
}

/** @return string|null The token, or null if it can't be decrypted (e.g. the keys changed). */
function er_wrike_decrypt(string $stored)
{
    if (strpos($stored, 'plain:') === 0) {
        $plain = base64_decode(substr($stored, 6), true);
        return $plain === false ? null : $plain;
    }

    if (strpos($stored, 'v1:') !== 0 || !function_exists('openssl_decrypt')) {
        return null;
    }

    $raw = base64_decode(substr($stored, 3), true);
    if ($raw === false || strlen($raw) <= 28) {
        return null;
    }

    $plain = openssl_decrypt(
        substr($raw, 28),
        'aes-256-gcm',
        er_wrike_encryption_key(),
        OPENSSL_RAW_DATA,
        substr($raw, 0, 12),
        substr($raw, 12, 16)
    );

    return $plain === false ? null : $plain;
}

/**
 * Send one request to the Wrike API.
 *
 * @param array|null $credentials ['token' => ..., 'host' => ...]; defaults to
 *                                er_wrike_credentials(). Passed explicitly when
 *                                testing a token before it's saved.
 *
 * @return array|WP_Error The response "data" array, or an error.
 */
function er_wrike_request(string $method, string $path, array $params = [], $credentials = null)
{
    if ($credentials === null) {
        $credentials = er_wrike_credentials();
    }
    if (is_wp_error($credentials)) {
        return $credentials;
    }

    $url  = "https://{$credentials['host']}/api/v4{$path}";
    $args = [
        'method'  => $method,
        'timeout' => 15,
        'headers' => ['Authorization' => 'Bearer ' . $credentials['token']],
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
