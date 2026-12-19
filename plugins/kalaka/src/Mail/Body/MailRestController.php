<?php

declare(strict_types=1);

namespace Kalaka\Mail\Body;

use Kalaka\Admin\Api\Access;
use Kalaka\Admin\Api\AdminAccess;
use Kalaka\Foundation\Api\Actor\UserActor;
use Kalaka\Mail\Api\MailAccess;
use Kalaka\Mail\Api\MailBodies;

/**
 * The REST controller of `kalaka_mail`, which the block editor uses. WordPress's own lets anyone read a
 * published post of a type in REST; a mail document is never for everyone, so every read is decided per
 * post by `Api\MailAccess` (the same check the post capabilities run): full access reads and writes all,
 * a grantee reads the templates of their event their actions cover and edits the ones their edit action
 * covers. A reader who may not edit a template gets its title and settings, never its content: there is
 * no read-only content view (D14). Writes are the post capabilities' (`create_posts` stays full access:
 * a template is made through the mail routes, where its event is known).
 */
final class MailRestController extends \WP_REST_Posts_Controller
{
    /**
     * @param \WP_REST_Request<array<string, mixed>> $request
     * @return bool|\WP_Error
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WordPress's method name
    public function get_items_permissions_check($request): bool|\WP_Error
    {
        if (current_user_can(AdminAccess::FULL_ACCESS)) {
            return parent::get_items_permissions_check($request);
        }
        $userId = get_current_user_id();
        if ($request['context'] === 'edit' && !current_user_can(MailAccess::EDIT_POSTS)) {
            return false;
        }

        return (new MailAccess())->holdsOnAnyEvent(
            $userId,
            MailAccess::VIEW_TEMPLATES,
            MailAccess::EDIT_TEMPLATES,
            MailAccess::VIEW_ACTION_MAILS,
            MailAccess::EDIT_ACTION_MAILS
        );
    }

    /**
     * @param \WP_REST_Request<array<string, mixed>> $request
     * @return bool|\WP_Error
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WordPress's method name
    public function get_item_permissions_check($request): bool|\WP_Error
    {
        if (current_user_can(AdminAccess::FULL_ACCESS)) {
            return parent::get_item_permissions_check($request);
        }
        $post = $this->get_post($request['id']);
        if (is_wp_error($post)) {
            return $post;
        }
        $access = new MailAccess();
        $userId = get_current_user_id();
        if (!$access->canReadPost($userId, $post->ID)) {
            return false;
        }

        return $request['context'] !== 'edit' || $access->canEditPost($userId, $post->ID);
    }

    /**
     * A grantee's list holds only the templates they may read, whatever the query asks: the readable
     * templates of the events their actions cover, intersected with the asked-for posts.
     *
     * @param \WP_REST_Request<array<string, mixed>> $request
     * @return \WP_REST_Response|\WP_Error
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WordPress's method name
    public function get_items($request): \WP_REST_Response|\WP_Error
    {
        if (current_user_can(AdminAccess::FULL_ACCESS)) {
            return parent::get_items($request);
        }
        $ids = $this->readableIds(get_current_user_id());
        $filter = static function (array $args) use ($ids): array {
            $asked = isset($args['post__in']) && is_array($args['post__in'])
                ? array_map('intval', $args['post__in'])
                : $ids;
            $args['post__in'] = array_values(array_intersect($asked, $ids)) ?: [0];

            return $args;
        };
        add_filter('rest_' . MailPosts::POST_TYPE . '_query', $filter);
        try {
            return parent::get_items($request);
        } finally {
            remove_filter('rest_' . MailPosts::POST_TYPE . '_query', $filter);
        }
    }

    /**
     * Without the edit action for this template, its content never reaches the response (D14).
     *
     * @param \WP_Post $item
     * @param \WP_REST_Request<array<string, mixed>> $request
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WordPress's method name
    public function prepare_item_for_response($item, $request): \WP_REST_Response
    {
        $response = parent::prepare_item_for_response($item, $request);
        if (
            !current_user_can(AdminAccess::FULL_ACCESS)
            && !(new MailAccess())->canEditPost(get_current_user_id(), $item->ID)
            && is_array($response->data)
        ) {
            unset($response->data['content']);
        }

        return $response;
    }

    /**
     * A body that a switched-on action mail uses is neither trashed nor deleted (`BodyInUse`).
     *
     * @param \WP_REST_Request<array<string, mixed>> $request
     * @return \WP_REST_Response|\WP_Error
     */
    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WordPress's method name
    public function delete_item($request): \WP_REST_Response|\WP_Error
    {
        if (BodyInUse::inUse((int) $request->get_param('id'))) {
            return BodyInUse::error();
        }

        return parent::delete_item($request);
    }

    /** @return list<int> the templates the user may read, over the events their grants cover */
    private function readableIds(int $userId): array
    {
        if ($userId < 1) {
            return [];
        }
        $access = new MailAccess();
        $ids = [];
        $bodies = new MailBodies();
        foreach ((new Access())->grantedEventIds(new UserActor($userId)) as $eventId) {
            foreach ($bodies->ofEvent($eventId) as $body) {
                if ($access->canReadPost($userId, $body->id)) {
                    $ids[] = $body->id;
                }
            }
        }

        return $ids;
    }
}
