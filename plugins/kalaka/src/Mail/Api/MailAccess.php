<?php

declare(strict_types=1);

namespace Kalaka\Mail\Api;

use Kalaka\Admin\Api\Access;
use Kalaka\Admin\Api\AdminAccess;
use Kalaka\Foundation\Api\Actor\UserActor;
use Kalaka\Foundation\Api\Module\ActionCatalogue;
use Kalaka\Mail\Body\MailPosts;
use Kalaka\Mail\Catalogue\ActionMailRepository;

/**
 * Who may do what with an event's mail, for the screens and the post capabilities: full access, or a grant
 * on the event carrying one of the mail actions the Mail module declares next to `kalaka_manual_mail`
 * (spec #435, D1–D8): the overview (`kalaka_view_mail_overview`), seeing templates
 * (`kalaka_view_mail_templates`), editing the templates no point uses (`kalaka_edit_mail_templates`,
 * which includes seeing them), seeing the action mails (`kalaka_view_action_mails`) and editing them
 * (`kalaka_edit_action_mails`, which includes seeing them and editing a template a point uses). No other
 * mail action includes another; `kalaka_manual_mail` alone opens no mail page and no template.
 *
 * A template a point uses (switched on or off) is edited by the action-mail edit action, never by the
 * template edit action; a template no point uses is edited by the template edit action. Seeing a template
 * follows its use: an unassigned one needs the template view, an assigned one either view. The levélkeret
 * itself, the site-wide pause and resume and clearing an event's queued mail stay full access only (D10).
 *
 * Event-level actions are checked here per event; WordPress's own primitive capabilities of the post type
 * are coarser (they name no event), so `userHasCap()` grants them to a holder of the matching action on
 * any event and `metaCaps()` decides every per-post call again.
 */
final class MailAccess
{
    /** D2: the event's mail figures, the deliveries that need a look and the manual send batches, by code. */
    public const VIEW_OVERVIEW = 'kalaka_view_mail_overview';

    /** D3: see the event's templates (title, where used, settings), the used ones included. */
    public const VIEW_TEMPLATES = 'kalaka_view_mail_templates';

    /** D4: create and edit the templates no point uses; includes `VIEW_TEMPLATES`. */
    public const EDIT_TEMPLATES = 'kalaka_edit_mail_templates';

    /** D5: see the event's action mail points and the payment reminder's moments. */
    public const VIEW_ACTION_MAILS = 'kalaka_view_action_mails';

    /** D6: switch points, assign templates, save the moments, edit a used template; includes `VIEW_ACTION_MAILS`. */
    public const EDIT_ACTION_MAILS = 'kalaka_edit_action_mails';

    /** The actions that open the event's „Levelezés” page (D15); `kalaka_manual_mail` is not one. */
    public const PAGE_ACTIONS = [
        self::VIEW_OVERVIEW,
        self::VIEW_TEMPLATES,
        self::EDIT_TEMPLATES,
        self::VIEW_ACTION_MAILS,
        self::EDIT_ACTION_MAILS,
    ];

    /**
     * The post type's meta capability names. They are distinct names, never `kalaka_full_access` itself:
     * with `map_meta_cap` off WordPress rewrites the asked meta cap to the name registered here before
     * the `map_meta_cap` filter runs, so each of these is how the filter tells an edit, a read and a
     * delete apart (and full access stays a plain capability of its own, never a capability name posts
     * remember). A full-access user holds them through `userHasCap()`; a grantee passes with no cap when
     * `metaCaps()` allows the post.
     */
    public const EDIT_POST_META = 'kalaka_mail_edit_post';

    public const READ_POST_META = 'kalaka_mail_read_post';

    public const DELETE_POST_META = 'kalaka_mail_delete_post';

    /** The capabilities of the `kalaka_mail` post type that name no post: WordPress checks them as a whole. */
    public const EDIT_POSTS = 'kalaka_mail_edit_posts';

    public const EDIT_OTHERS_POSTS = 'kalaka_mail_edit_others_posts';

    public const DELETE_POSTS = 'kalaka_mail_delete_posts';

    public const DELETE_OTHERS_POSTS = 'kalaka_mail_delete_others_posts';

    public const DELETE_PRIVATE_POSTS = 'kalaka_mail_delete_private_posts';

    public const DELETE_PUBLISHED_POSTS = 'kalaka_mail_delete_published_posts';

    public const EDIT_PRIVATE_POSTS = 'kalaka_mail_edit_private_posts';

    public const EDIT_PUBLISHED_POSTS = 'kalaka_mail_edit_published_posts';

    public const PUBLISH_POSTS = 'kalaka_mail_publish_posts';

    public const READ_PRIVATE_POSTS = 'kalaka_mail_read_private_posts';

    public const CREATE_POSTS = 'kalaka_mail_create_posts';

    /** The write-side primitive capabilities, which an editor of any event holds as a whole. */
    private const EDITOR_CAPS = [
        self::EDIT_POSTS,
        self::EDIT_OTHERS_POSTS,
        self::DELETE_POSTS,
        self::DELETE_OTHERS_POSTS,
        self::DELETE_PRIVATE_POSTS,
        self::DELETE_PUBLISHED_POSTS,
        self::EDIT_PRIVATE_POSTS,
        self::EDIT_PUBLISHED_POSTS,
        self::PUBLISH_POSTS,
    ];

    public function __construct(
        private readonly Access $access = new Access(),
        private readonly MailPosts $posts = new MailPosts(),
        private readonly ActionMailRepository $mails = new ActionMailRepository(),
    ) {
    }

    /** Whether the user has full access. */
    public function isFull(int $userId): bool
    {
        return AdminAccess::userIsFull($userId);
    }

    /**
     * The mail rights of the user on the event: full access (every right), or the actions its grants on
     * the event carry, with the edit actions including their views (D4, D6).
     *
     * @return array{full: bool, overview: bool, view_templates: bool, edit_templates: bool,
     *     view_action_mails: bool, edit_action_mails: bool}
     */
    public function rights(int $userId, int $eventId): array
    {
        $full = $this->isFull($userId);
        $held = $full ? [] : $this->grantActions($userId, $eventId);
        $has = static fn (string $action): bool => in_array($action, $held, true);

        return [
            'full' => $full,
            'overview' => $full || $has(self::VIEW_OVERVIEW),
            'view_templates' => $full || $has(self::VIEW_TEMPLATES) || $has(self::EDIT_TEMPLATES),
            'edit_templates' => $full || $has(self::EDIT_TEMPLATES),
            'view_action_mails' => $full || $has(self::VIEW_ACTION_MAILS) || $has(self::EDIT_ACTION_MAILS),
            'edit_action_mails' => $full || $has(self::EDIT_ACTION_MAILS),
        ];
    }

    /** Whether the user may reach the event's „Levelezés” page at all (D15): full access, or any of D2–D6. */
    public function canReachMailPage(int $userId, int $eventId): bool
    {
        if ($this->isFull($userId)) {
            return true;
        }
        $held = $this->grantActions($userId, $eventId);

        return array_intersect(self::PAGE_ACTIONS, $held) !== [];
    }

    /** Whether the user holds one of the actions on any event (the coarse primitive capabilities' read). */
    public function holdsOnAnyEvent(int $userId, string ...$actions): bool
    {
        if ($userId < 1) {
            return false;
        }
        foreach ($this->access->grantedEventIds(new UserActor($userId)) as $eventId) {
            if (array_intersect($actions, $this->grantActions($userId, $eventId)) !== []) {
                return true;
            }
        }

        return false;
    }

    /** The point key that uses the template, or null when no point of its event does (on or off). */
    public function assignedPoint(int $postId): ?string
    {
        $eventId = $this->posts->eventOf($postId);
        if ($eventId === null) {
            return null;
        }
        foreach ($this->mails->ofEvent($eventId) as $entry) {
            if ($entry->bodyId === $postId) {
                return $entry->mail;
            }
        }

        return null;
    }

    /** Whether the user may read this template: its event's template view, or for a used one also the action view. */
    public function canReadPost(int $userId, int $postId): bool
    {
        if ($this->isFull($userId)) {
            return true;
        }
        $eventId = $this->posts->eventOf($postId);
        if ($eventId === null || $userId < 1) {
            return false;
        }
        $rights = $this->rights($userId, $eventId);

        return $rights['view_templates']
            || ($this->assignedPoint($postId) !== null && $rights['view_action_mails']);
    }

    /**
     * Whether the user may edit (and so publish, unpublish and trash) this template: the template edit
     * action for one no point uses, the action-mail edit action for one a point uses (D4, D6).
     */
    public function canEditPost(int $userId, int $postId): bool
    {
        if ($this->isFull($userId)) {
            return true;
        }
        $eventId = $this->posts->eventOf($postId);
        if ($eventId === null || $userId < 1) {
            return false;
        }
        $rights = $this->rights($userId, $eventId);

        return $this->assignedPoint($postId) === null
            ? $rights['edit_templates']
            : $rights['edit_action_mails'];
    }

    /**
     * `map_meta_cap`: the per-post edit, read and delete of a `kalaka_mail` post are this check, not the
     * capability the post type maps them to. With `map_meta_cap` off, WordPress hands the filter the
     * registered name above, never the core meta name (it rewrites `$cap` before filtering), so both
     * spellings are matched here. Full access keeps its required cap (held through `userHasCap()`); a
     * grantee the check passes needs no cap, and any other user gets `do_not_allow`.
     *
     * @param list<string> $caps
     * @param array<int, mixed> $args
     * @return list<string>
     *
     * @internal the `map_meta_cap` filter
     */
    public static function metaCaps(array $caps, string $cap, int $userId, array $args): array
    {
        $kind = match ($cap) {
            'read_post', self::READ_POST_META => 'read',
            'edit_post', self::EDIT_POST_META, 'delete_post', self::DELETE_POST_META => 'write',
            default => null,
        };
        if ($kind === null) {
            return $caps;
        }
        $postId = isset($args[0]) && is_numeric($args[0]) ? (int) $args[0] : 0;
        if ($postId < 1 || get_post_type($postId) !== MailPosts::POST_TYPE) {
            return $caps;
        }
        $access = new self();
        if ($access->isFull($userId)) {
            return $caps;
        }
        $allowed = $kind === 'read'
            ? $access->canReadPost($userId, $postId)
            : $access->canEditPost($userId, $postId);

        return $allowed ? [] : ['do_not_allow'];
    }

    /**
     * `user_has_cap`: the post type's primitive capabilities name no event, so a holder of the matching
     * action on any event holds the write-side ones as a whole (the per-post check still decides every
     * post), and anyone who may see templates holds the private-read one. Creating a post through
     * WordPress's own routes stays full access: a template is made through the mail routes, where the
     * event is known (D4, D6). Full access holds every one, as it held the site-wide capability before.
     *
     * @param array<string, mixed> $allcaps
     * @param list<string> $caps
     * @param array<int, mixed> $args
     * @return array<string, mixed>
     *
     * @internal the `user_has_cap` filter
     */
    public static function userHasCap(array $allcaps, array $caps, array $args, \WP_User $user): array
    {
        $mailCaps = [
            ...self::EDITOR_CAPS,
            self::READ_PRIVATE_POSTS,
            self::CREATE_POSTS,
            self::EDIT_POST_META,
            self::READ_POST_META,
            self::DELETE_POST_META,
        ];
        $wanted = array_values(array_intersect($caps, $mailCaps));
        if ($wanted === []) {
            return $allcaps;
        }
        $access = new self();
        if ($access->isFull($user->ID)) {
            foreach ($wanted as $cap) {
                $allcaps[$cap] = true;
            }

            return $allcaps;
        }
        $editor = $access->holdsOnAnyEvent($user->ID, self::EDIT_TEMPLATES, self::EDIT_ACTION_MAILS);
        $reader = $editor || $access->holdsOnAnyEvent(
            $user->ID,
            self::VIEW_TEMPLATES,
            self::VIEW_ACTION_MAILS
        );
        foreach ($wanted as $cap) {
            if (
                ($editor && in_array($cap, self::EDITOR_CAPS, true))
                || ($reader && $cap === self::READ_PRIVATE_POSTS)
            ) {
                $allcaps[$cap] = true;
            }
        }

        return $allcaps;
    }

    /**
     * The `kalaka_event_id` meta's auth callback: a grantee writes it only as the editor of the template
     * (the same value the editor resends passes WordPress's own check without it), and a change to
     * another event is refused before that, in `BodyInUse` — the event is set when the template is made.
     *
     * @internal the meta's `auth_callback`
     */
    public static function eventMetaAuth(bool $allowed, string $metaKey, int $postId, int $userId): bool
    {
        return (new self())->canEditPost($userId, $postId);
    }

    /**
     * The `kalaka_uses_frame` meta's auth callback: whether a template uses the levélkeret is set by who
     * may edit the template (D4 for an unused one, D6 for a used one).
     *
     * @internal the meta's `auth_callback`
     */
    public static function frameMetaAuth(bool $allowed, string $metaKey, int $postId, int $userId): bool
    {
        return (new self())->canEditPost($userId, $postId);
    }

    /**
     * The actions the user's valid grants on the event carry, offered by the catalogue still: an action
     * no longer offered counts as absent from every grant, as in `AdminAccess`.
     *
     * @return list<string>
     */
    private function grantActions(int $userId, int $eventId): array
    {
        if ($userId < 1) {
            return [];
        }
        $catalogue = ActionCatalogue::current();

        return array_values(array_filter(
            $this->access->actionsOn(new UserActor($userId), $eventId),
            static fn (string $action): bool => $catalogue->has($action)
        ));
    }
}
