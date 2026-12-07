<?php

namespace TSJIPPY\FRONTENDPOSTING;

use TSJIPPY;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Gets all the pages who have not been edited recently and are not static
 * 
 * @param   array   $postTypes  The posttypes to get old pages for
 *
 * @return    array    Array of post objects
 */
function getOldPages($postTypes, $maxAge='')
{
    if(empty($maxAge)){
        $maxAge    = SETTINGS['max-page-age'] ?? 6;
    }

    //Get all pages without the static content meta key who have been edited last more than X months ago
    return get_posts(array(
        'numberposts' => -1,
        'post_type'   => $postTypes,
        'orderby'     => 'modified',
        'meta_query' => array(
            array(
                'key'     => 'tsjippy_static_content',
                'compare' => 'NOT EXISTS'
            )
        ),
        'date_query' => [
            'column' => 'post_modified',
            'before' => "$maxAge months ago at midnight",
        ],
    ));
}

/**
 * Sends a warning to content managers if a pending post is published
 *
 * @param object $post The post object
 * @param bool $update Whether this is an update or a new post
 *
 * @return void
 */
function sendPendingPostWarning(object $post, $update)
{
    //Do not continue if already send
    if (!empty(get_post_meta($post->ID, 'tsjippy_pending_notification_send', true))) {
        return;
    }


    $roles    = SETTINGS['content-manager-roles'] ?? [];

    //get all the content managers
    $users = get_users(array(
        'role__in'    => $roles,
    ));

    if ($update) {
        $actionText = 'updated';
    } else {
        $actionText = 'created';
    }

    $type = $post->post_type;

    //send notification to all content managers
    $url            = get_permalink(SETTINGS['front-end-post-page'] ?? createDefaultPages('front-end-post-page'));

    $url            = add_query_arg(['post-id' => $post->ID], $url);
    $authorName        = get_userdata($post->post_author)->display_name;

    foreach ($users as $user) {
        $pendingPostEmail    = new PendingPostEmail($user, $authorName, $actionText, $type, $url);
        $pendingPostEmail->filterMail();

        //Send e-mail
        wp_mail($user->user_email, $pendingPostEmail->subject, $pendingPostEmail->message);

    }

    //Mark warning as send
    update_metadata('post', $post->ID, 'tsjippy_pending_notification_send', true);
}

//Delete the indicator that the warning has been send
add_action('transition_post_status', __NAMESPACE__ . '\onStatusChange', 10, 3);
/**
 * Deletes the indicator that the pending post warning has been send when a post is published
 *
 * @param string $newStatus The new status of the post
 *     @param string $oldStatus The old status of the post
 * @param object $post The post object
 *
 * @return void
 */
function onStatusChange($newStatus, $oldStatus, $post)
{
    if ($newStatus == 'publish' && $oldStatus == 'pending') {
        delete_post_meta($post->ID, 'tsjippy_pending_notification_send');
    }
}

//Allow display attributes in post content
add_filter('safe_style_css',  __NAMESPACE__ . '\safeStyles');
/**
 * Adds display to the list of safe style attributes
 *
 * @param array $styles The list of safe style attributes
 *
 * @return array The updated list of safe style attributes
 */
function safeStyles($styles)
{
    $styles[] = 'display';
    return $styles;
}

/**
 * Checks if the current user is allowed to edit a post
 *
 * @param object|int $post      The post object or post ID to check pass false for new post
 *
 * @return    boolean            True if allowed
 */
function allowedToEdit($post)
{
    if(
        (
            !is_user_logged_in() ||
            (
                isset($_POST['_wpnonce']) && 
                !TSJIPPY\verifyNonce('_wpnonce', 'wp_rest')
            )
        )
    ){
        return false;
    }

    if (is_numeric($post)) {
        $post    = get_post($post);
    }

    $postType   = TSJIPPY\sanitize($_POST['post-type'] ?? '');

    if(empty($post) && $postType && !current_user_can( 'edit_posts' )){
        return false;
    }

    $user         = wp_get_current_user();
    $postAuthor   = $post->post_author ?? '';
    $postCategory = $post->post_category ?? '';
    $jobs         = (array)get_user_meta($user->ID, "tsjippy_jobs", true);

    if (
        current_user_can('administrator') ||
        $postAuthor == $user->ID                                                     ||    // Own page
        isset($jobs[$post->ID ?? -1])                                                ||    // job safe
        apply_filters('tsjippy-frontend-content-edit-rights', false, $postCategory)  ||    // external filter
        (
            !empty($post) && current_user_can('edit_post', $post->ID )  
        ) ||
        (
            empty($post) && current_user_can('edit_posts')
        )                                  // user has permission to edit any post
    ) {
        return true;
    }

    /**
     * Filters if we are allowed to edit the given post
     * 
     * @param bool      $allowed    Default false
     * @param \WP_Post  $post       The post to check permission for
     */
    return apply_filters('tsjippy-frontend-posting-allowed-to-edit', false, $post);
}

//Add post edit button
add_filter('the_content', __NAMESPACE__ . '\filterContent', 15, 2);
/**
 * Filters the content to add an edit button for allowed users
 *
 * @param string $content The post content
 * @param string $caller The caller of the filter
 *
 * @return string The updated content
 */
function filterContent($content, $caller = '')
{
    //Do not show if:
    if (
        !is_user_logged_in()                             ||    // not logged in or
        //!is_singular()                                     ||  // it is not a single page
        is_tax()                                        ||    // not an archive page
        is_front_page()                                    ||    // is the front page
        $caller == 'mailchimp'                                // mailchimp
    ) {
        return $content;
    }

    global $post;

    //This is a draft
    if (isset($_GET['p']) || isset($_GET['page_id'])) {
        if (isset($_GET['p'])) {
            $postId     = TSJIPPY\sanitize($_GET['p']);
        } else {
            $postId     = (int) $_GET['page_id'];
        }
        //published
    } else {
        $postId         = $post->ID;
    }

    $postViewRoles    = get_post_meta($postId, 'tsjippy_post_view_roles');
    if (!empty($postViewRoles) && is_array($postViewRoles)) {
        $type        = get_post_meta($postId, 'tsjippy_permission_filter_type', true);

        if (!empty($type)) {
            $roles         = get_userdata(get_current_user_id())->roles;
            $match        = array_intersect($postViewRoles, $roles);

            if (
                (
                    $type     == 'block'    &&
                    $match    == true
                ) ||
                (
                    $type     == 'allow'    &&
                    $match    == false
                )
            ) {
                return '<div class="error">You have no permission to see this</div>';
            }
        }
    }

    $buttonHtml    = '';
    //Add an edit page button if:
    if (allowedToEdit($post)) {
        $type         = str_replace('-', ' ', $post->post_type);
        $buttonText = "Edit this " . esc_attr($type);

        if (has_blocks($post->post_content)) {
            $url    = get_edit_post_link($post->ID);
            $buttonHtml    = "<a href='" . esc_url($url) . "' class='button' class='page-edit'>" . esc_html($buttonText) . "</a>";
        }elseif ($type == 'attachment') {
            $url            = admin_url("post.php?post=$post->ID&action=edit");
            $buttonHtml    = "<a href='" . esc_url($url) . "' class='button' class='page-edit'>" . esc_html($buttonText) . "</a>";
        } else {
            $buttonHtml    = "<button type='button' class='button small hidden page-edit' data-post-id='" . (int) $postId . "'>" . esc_html($buttonText) . "</button>";
        }
    }
    $buttonHtml    = wp_kses_post(apply_filters('tsjippy-frontend-content-post-edit-button', $buttonHtml, $post, $content));

    return $buttonHtml . "<div class='content-wrapper'>$content</div>";
}

add_filter('tsjippy-template-filter',  __NAMESPACE__ . '\templateFilter');
/**
 * Filters the template to show a custom template for attachments
 *
 * @param string $templateFile The original template file
 * @return string The updated template file
 */
function templateFilter($templateFile)
{
    if (str_contains($templateFile, 'single-attachment')) {
        return PLUGINPATH . 'templates/single-attachment.php';
    }

    return $templateFile;
}

add_filter('display_post_states', __NAMESPACE__ . '\postStatus', 10, 2);
/**
 * Adds display to the list of safe style attributes
 *
 * @param array $states The list of post states
 * @param object $post The post object
 *
 * @return array The updated list of safe style attributes
 */
function postStatus($states, $post)
{
    if ($post->ID == (SETTINGS['front-end-post-page'] ?? createDefaultPages('front-end-post-page'))) {
        $states[] = __('Frontend posting page', '%TEXTDOMAIN%');
    } elseif ($post->ID == (SETTINGS['pending-posts-page'] ?? createDefaultPages('pending-posts-page'))) {
        $states[] = __('Pending posts page', '%TEXTDOMAIN%');
    }

    return $states;
}

/**
 * Adds an indicator to the menu item for the pending posts page and its parents
 */
add_filter( 'wp_nav_menu_objects', function($items, $args ){
    //Get all the posts with a pending status
    $pendingPosts     = get_posts(
        array(
            'post_status'    => 'pending',
            'post_type'      => 'any',
            'numberposts'    => -1
        )
    );

    //Get all the posts with a pending revision
    $pendingRevisions     = get_posts(
        array(
            'post_status'    => 'inherit',
            'post_type'      => 'change',
            'numberposts'    => -1
        )
    );

    // No Pending Posts
    if (empty($pendingPosts) && empty($pendingRevisions)) {
        return $items;
    }

    $pendingTotal   = count($pendingPosts) + count($pendingRevisions);

    TSJIPPY\addMenuIcon($pendingTotal, SETTINGS['pending-posts-page'], $items);

    return $items;
}, 10, 2);
