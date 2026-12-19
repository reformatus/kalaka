<?php

declare(strict_types=1);

namespace Kalaka\Mail\Rest;

use Kalaka\Admin\Api\Access;
use Kalaka\Admin\Api\AdminAccess;
use Kalaka\Admin\Api\ViewQuery;
use Kalaka\Events\Api\Event;
use Kalaka\Events\Api\EventState;
use Kalaka\Events\Api\Events;
use Kalaka\Foundation\Api\Actor\UserActor;
use Kalaka\Foundation\Api\Entry\Boundary;
use Kalaka\Foundation\Api\Error\NotFound;
use Kalaka\Foundation\Api\Error\PermissionDenied;
use Kalaka\Mail\Api\ActionMail;
use Kalaka\Mail\Api\ActionMailSettings;
use Kalaka\Mail\Api\BatchInfo;
use Kalaka\Mail\Api\Deliveries;
use Kalaka\Mail\Api\EventMailStats;
use Kalaka\Mail\Api\MailBodies;
use Kalaka\Mail\Api\MailBodyInfo;
use Kalaka\Mail\Api\MailAccess;
use Kalaka\Mail\Api\MailHold;
use Kalaka\Mail\Api\MailStats;
use Kalaka\Mail\Api\MailTemplates;
use Kalaka\Mail\Api\ManualMails;
use Kalaka\Mail\Api\PaymentReminder;
use Kalaka\Mail\Api\Reminders;
use Kalaka\Mail\Api\TroubledDelivery;
use Kalaka\Mail\Manual\SendManualMail;
use Kalaka\Mail\Pause\MailState;

/**
 * The mail screens' reads under `kalaka-admin/v1`, each through `Boundary::route()`. Delivery only: every rule
 * (what a mail may be switched to, what a clear may do, who a manual mail may reach) is the use case's or the
 * `Api` read's own, and the JSON carries what they say. Times are UTC `Y-m-d\TH:i:s\Z`; a user is
 * `{id, name}`, or null for the system and the command line.
 *
 * The site-wide sender read's gate is full access. An event route's gate is the event right it serves
 * (`Api\MailAccess`: the overview for the troubled list and the batches, the template edit for a new
 * unassigned template, the action-mail edit for a point's new template and the reminder preview, any
 * mail section for the event read, whose payload then carries only the parts the rights allow: no
 * levélkeret, no counts, no switches for a viewer). The preview's gate is `Access::mayReachAdmin()` and
 * its access check (`AdminAccess::check()`) runs inside the read, before anything about the codes. An
 * event's existence is checked after the gate (404).
 *
 * - `GET /events/{id}/mail`: the event's mail page: the action mails (the sending points) with `can` and
 *   `refusals` of a switch, the `template` each holds (`{id, status, title, subject, modified, uses_frame,
 *   edit_url}` or null), why it cannot be switched on (`enable_unavailable`, the switch check's own
 *   answer: `no_template`, `template_draft` or null) and whether an act queues it on this line (`wired`),
 *   the bodies, the counts and `can.clear_event`.
 *   `can.enable` is the point's own switch-on capability (the same check the use case runs). [UNAPPROVED N1176]
 * - `POST /events/{id}/mail/templates`: a new draft template of the event with no point (the screen's
 *   unassigned templates); no point changes and nothing switches off; `{id, edit_url}` (through
 *   `Api\MailTemplates::createDraft()`). [UNAPPROVED N1184]
 * - `POST /events/{id}/mail/points/{mail}/template`: a new draft template for the point, assigned to it, the point
 *   switched off; `{id, edit_url}` (the other write here, through `Api\MailTemplates`).
 * - `GET /mail`: the sender: the pause, the errors in a row, the budget and its default, the pending count and
 *   each event's name, counts and `can.clear_event` (an archived event is listed only while something of it is
 *   queued or failed).
 * - `GET /events/{id}/mail/troubled`: the event's deliveries that need a look, each by registration `code` and
 *   `name` (the display name through the viewer's held view; null without name access).
 * - `GET /events/{id}/mail/batches` and `…/batches/{batch}`: the manual mail's own record, never the deliveries;
 *   a batch's members carry `name` beside `code`.
 * - `POST /events/{id}/mail/manual/preview` with `{selection}`: who a send to the selection would reach. The
 *   selection is `{codes}`, or `{view, grant, filters?, search?}`: every row of the viewer's held view that the
 *   grid's filters and search leave, across all pages, resolved here as the grid's rows route reads them. `count`
 *   is the number of codes the selection names now; `names` maps each queued or skipped code to its display name
 *   through the viewer's held view (null without name access).
 */
final class MailRoutes
{
    public const NAMESPACE = 'kalaka-admin/v1';

    private const EVENT = '/events/(?P<id>[1-9][0-9]*)';

    private const TIME = 'Y-m-d\TH:i:s\Z';

    /** `rest_api_init` */
    public static function register(): void
    {
        $id = ['type' => 'integer', 'minimum' => 1, 'required' => true];
        $full = [self::class, 'permission'];

        Boundary::route(self::NAMESPACE, self::EVENT . '/mail', [
            'methods' => 'GET',
            'callback' => [self::class, 'eventMail'],
            'permission_callback' => [self::class, 'permissionForAnyMailSection'],
            'args' => ['id' => $id],
        ]);
        Boundary::route(self::NAMESPACE, '/mail', [
            'methods' => 'GET',
            'callback' => [self::class, 'sender'],
            'permission_callback' => $full,
        ]);
        Boundary::route(self::NAMESPACE, self::EVENT . '/mail/troubled', [
            'methods' => 'GET',
            'callback' => [self::class, 'troubled'],
            'permission_callback' => [self::class, 'permissionForOverview'],
            'args' => ['id' => $id],
        ]);
        Boundary::route(self::NAMESPACE, self::EVENT . '/mail/batches', [
            'methods' => 'GET',
            'callback' => [self::class, 'batches'],
            'permission_callback' => [self::class, 'permissionForOverview'],
            'args' => ['id' => $id],
        ]);
        Boundary::route(self::NAMESPACE, self::EVENT . '/mail/batches/(?P<batch>[1-9][0-9]*)', [
            'methods' => 'GET',
            'callback' => [self::class, 'batch'],
            'permission_callback' => [self::class, 'permissionForOverview'],
            'args' => ['id' => $id, 'batch' => ['type' => 'integer', 'minimum' => 1, 'required' => true]],
        ]);
        Boundary::route(self::NAMESPACE, self::EVENT . '/mail/templates', [
            'methods' => 'POST',
            'callback' => [self::class, 'newUnassignedTemplate'],
            'permission_callback' => [self::class, 'permissionForEditTemplates'],
            'args' => ['id' => $id],
        ]);
        Boundary::route(self::NAMESPACE, self::EVENT . '/mail/points/(?P<mail>[a-z_]+)/template', [
            'methods' => 'POST',
            'callback' => [self::class, 'newTemplate'],
            'permission_callback' => [self::class, 'permissionForEditActionMails'],
            'args' => ['id' => $id, 'mail' => ['type' => 'string', 'required' => true]],
        ]);
        // The selection is the use case's own schema (codes, or a view with the grid's filters and search), so a
        // client learns the rule before a send.
        $selection = (new SendManualMail())->inputSchema()['properties']['selection'] ?? [];
        Boundary::route(self::NAMESPACE, self::EVENT . '/mail/reminder/preview', [
            'methods' => 'POST',
            'callback' => [self::class, 'reminderPreview'],
            'permission_callback' => [self::class, 'permissionForEditActionMails'],
            'args' => ['id' => $id, 'moments' => ['required' => false]],
        ]);
        Boundary::route(self::NAMESPACE, self::EVENT . '/mail/manual/preview', [
            'methods' => 'POST',
            'callback' => [self::class, 'preview'],
            'permission_callback' => [self::class, 'permissionToPreview'],
            'args' => ['id' => $id, 'selection' => ['required' => true] + $selection],
        ]);
    }

    /** @throws PermissionDenied without full access */
    public static function permission(): bool
    {
        if (!current_user_can(AdminAccess::FULL_ACCESS)) {
            throw new PermissionDenied();
        }

        return true;
    }

    /** @throws PermissionDenied without the overview right on the event */
    public static function permissionForOverview(\WP_REST_Request $request): bool
    {
        return self::permissionFor($request, static fn (array $rights): bool => $rights['overview']);
    }

    /** @throws PermissionDenied without the template edit right on the event */
    public static function permissionForEditTemplates(\WP_REST_Request $request): bool
    {
        return self::permissionFor($request, static fn (array $rights): bool => $rights['edit_templates']);
    }

    /** @throws PermissionDenied without the action-mail edit right on the event */
    public static function permissionForEditActionMails(\WP_REST_Request $request): bool
    {
        return self::permissionFor($request, static fn (array $rights): bool => $rights['edit_action_mails']);
    }

    /** @throws PermissionDenied without any mail section on the event */
    public static function permissionForAnyMailSection(\WP_REST_Request $request): bool
    {
        return self::permissionFor(
            $request,
            static fn (array $rights): bool => $rights['overview'] || $rights['view_templates']
                || $rights['view_action_mails']
        );
    }

    /**
     * @param \Closure(array{full: bool, overview: bool, view_templates: bool, edit_templates: bool,
     *     view_action_mails: bool, edit_action_mails: bool}): bool $allows
     * @throws PermissionDenied
     */
    private static function permissionFor(\WP_REST_Request $request, \Closure $allows): bool
    {
        $eventId = (int) $request->get_param('id');
        $rights = (new MailAccess())->rights(get_current_user_id(), $eventId);
        if (!$allows($rights)) {
            throw new PermissionDenied();
        }

        return true;
    }

    /**
     * The preview's gate: full access or at least one grant; the read decides for the codes asked.
     *
     * @throws PermissionDenied
     */
    public static function permissionToPreview(): bool
    {
        if (!Access::mayReachAdmin(get_current_user_id())) {
            throw new PermissionDenied();
        }

        return true;
    }

    /**
     * @param \WP_REST_Request<array<string, mixed>> $request
     * @throws NotFound for an event that does not exist
     */
    public static function eventMail(\WP_REST_Request $request): \WP_REST_Response
    {
        $event = self::event($request);
        $eventId = $event->id;
        $access = new MailAccess();
        $userId = get_current_user_id();
        $rights = $access->rights($userId, $eventId);
        $settings = new ActionMailSettings();
        $mails = $settings->ofEvent($eventId);
        $bodies = (new MailBodies())->ofEvent($eventId);
        $facts = [];
        foreach ($bodies as $body) {
            $facts[$body->id] = $body->facts;
        }
        $switches = $settings->switchesOf($mails, $event, $facts);
        $stats = $rights['overview']
            ? ((new MailStats())->ofEvents([$eventId])[$eventId] ?? new EventMailStats())
            : new EventMailStats();
        $shownBodies = $rights['view_templates']
            ? $bodies
            : array_values(array_filter(
                $rights['view_action_mails'] ? $bodies : [],
                static fn (MailBodyInfo $body): bool => $body->usedBy !== null
            ));

        return new \WP_REST_Response([
            'event_id' => $eventId,
            'held' => MailHold::isHeld($event),
            'layout_html' => $rights['full'] ? $mails->layoutHtml : null,
            'mails' => $rights['view_action_mails'] ? array_map(
                static function (array $mail) use ($switches, $bodies, $rights): array {
                    $switch = $switches[$mail['mail']];
                    if (!$rights['edit_action_mails']) {
                        $switch['can'] = ['enable' => false, 'switch_off' => false];
                    }

                    return $mail + $switch + self::point($mail, $bodies, $rights['edit_action_mails']);
                },
                $mails->toArray()['mails']
            ) : [],
            'bodies' => array_map(static fn (MailBodyInfo $body): array => [
                'id' => $body->id,
                'subject' => $body->subject,
                'status' => $body->status,
                'used_by' => $body->usedBy,
                'modified' => self::time($body->modified),
                'uses_frame' => $body->usesFrame,
                'edit_url' => $access->canEditPost($userId, $body->id) ? $body->editUrl : null,
            ], $shownBodies),
            'stats' => [
                'queued' => $stats->queued,
                'sent' => $stats->sent,
                'failed' => $stats->failed,
                'with_error' => $stats->withError,
                'stuck_sending' => $stats->stuckSending,
            ],
            'can' => ['clear_event' => $rights['full'] && MailHold::mayClear($event)],
            'reminder' => [
                'moments' => $rights['view_action_mails'] ? (new Reminders())->momentsOf($eventId) : [],
            ],
        ]);
    }

    /**
     * `POST /events/{id}/mail/reminder/preview`: how many reminder mails the next periodic run would queue
     * (D13) — with the posted `moments` when the dialog asks before saving them, else with the stored ones.
     * The one pending read (`ReminderPending`) the run itself queues from, so the number cannot disagree.
     *
     * @param \WP_REST_Request<array<string, mixed>> $request
     * @throws NotFound for an event that does not exist
     */
    public static function reminderPreview(\WP_REST_Request $request): \WP_REST_Response
    {
        $event = self::event($request);
        $now = \Kalaka\Foundation\Api\UseCase\Runner::current()->clock()->now();
        $count = (new Reminders())->pendingCount($event, $request->get_param('moments'), $now);

        return new \WP_REST_Response(['count' => $count]);
    }

    public static function sender(): \WP_REST_Response
    {
        $stats = new MailStats();
        $site = $stats->site();
        $eventIds = $stats->eventIds();
        $sent = MailHold::sentEventIds();
        $found = new Events();
        $events = [];
        foreach ($stats->ofEvents($eventIds) as $eventId => $count) {
            $event = $found->find($eventId);
            // An archived event drops off the list once nothing of it is queued or failed.
            $done = $count->queued + $count->failed === 0;
            if ($event === null || ($event->state() === EventState::Archived && $done)) {
                continue;
            }
            $events[] = [
                'event_id' => $eventId,
                'name' => $event->name,
                'held' => !in_array($eventId, $sent, true),
                'queued' => $count->queued,
                'sent' => $count->sent,
                'failed' => $count->failed,
                'with_error' => $count->withError,
                'stuck_sending' => $count->stuckSending,
                'can' => ['clear_event' => MailHold::mayClear($event)],
            ];
        }
        $paused = $site->paused;

        return new \WP_REST_Response([
            'paused' => $paused === null ? null : [
                'cause' => $paused->cause,
                'since' => self::time($paused->since),
                'by' => self::user($paused->byUserId),
                'delivery' => $paused->deliveryId === null
                    ? null
                    : ['id' => $paused->deliveryId, 'event_id' => $paused->deliveryEventId],
                'error' => $paused->error,
            ],
            'errors_in_row' => $site->errorsInRow,
            'hourly_budget' => $site->hourlyBudget,
            'hourly_budget_default' => MailState::DEFAULT_HOURLY_BUDGET,
            'queued' => $site->queued,
            'events' => $events,
            // State, not refusals: each use case answers false or 0 to a no-op.
            'can' => [
                'pause' => $paused === null,
                'resume' => $paused !== null,
                'clear_queue' => $site->queued > 0,
                'set_budget' => true,
            ],
        ]);
    }

    /**
     * @param \WP_REST_Request<array<string, mixed>> $request
     * @throws NotFound for an event that does not exist
     */
    public static function troubled(\WP_REST_Request $request): \WP_REST_Response
    {
        $event = self::event($request);
        $deliveries = (new Deliveries())->troubled($event->id);
        $names = self::names(
            $event->id,
            array_map(static fn (TroubledDelivery $delivery): string => $delivery->code, $deliveries)
        );

        return new \WP_REST_Response(array_map(static fn (TroubledDelivery $delivery): array => [
            'id' => $delivery->id,
            'code' => $delivery->code,
            'name' => $names[$delivery->code] ?? null,
            'mail' => $delivery->mail,
            'label' => $delivery->action?->label()
                ?? ($delivery->mail === PaymentReminder::KEY ? PaymentReminder::LABEL : null),
            'kind' => $delivery->kind->value,
            'status' => $delivery->status,
            'attempts' => $delivery->attempts,
            'queued_at' => self::time($delivery->queuedAt),
            'last_attempt_at' => self::time($delivery->lastAttemptAt),
            'error' => $delivery->error,
            'batch_id' => $delivery->batchId,
        ], $deliveries));
    }

    /**
     * @param \WP_REST_Request<array<string, mixed>> $request
     * @throws NotFound for an event that does not exist
     */
    public static function batches(\WP_REST_Request $request): \WP_REST_Response
    {
        $event = self::event($request);

        return new \WP_REST_Response(array_map(
            static fn (BatchInfo $batch): array => self::batchData($batch),
            (new ManualMails())->batches($event->id)
        ));
    }

    /**
     * @param \WP_REST_Request<array<string, mixed>> $request
     * @throws NotFound for an event or a batch of the event that does not exist
     */
    public static function batch(\WP_REST_Request $request): \WP_REST_Response
    {
        $event = self::event($request);
        $batch = (new ManualMails())->batch($event->id, (int) $request->get_param('batch')) ?? throw new NotFound();
        $names = $batch->members === null
            ? []
            : self::names($event->id, array_column($batch->members, 'code'));

        return new \WP_REST_Response(self::batchData($batch, $names));
    }

    /**
     * Who a send to the selection would reach. The read checks the actor's access to every code first, an unknown
     * code and one outside the view alike; only then does anything about the event come back, the bodies a
     * send may use (published, `{id, subject}`) among it. `names` holds the display name of each queued or
     * skipped code through the viewer's held view (null without name access).
     *
     * @param \WP_REST_Request<array<string, mixed>> $request
     */
    public static function preview(\WP_REST_Request $request): \WP_REST_Response
    {
        $eventId = (int) $request->get_param('id');
        $plan = (new ManualMails())->preview(
            ['event_id' => $eventId, 'selection' => $request->get_param('selection')],
            new UserActor(get_current_user_id())
        );
        $codes = array_merge($plan['queue'], array_column($plan['skipped'], 'code'));

        return new \WP_REST_Response([
            'queue' => $plan['queue'],
            'skipped' => $plan['skipped'],
            'unknown' => $plan['unknown'],
            'count' => $plan['count'],
            'names' => self::names($eventId, $codes),
            'bodies' => (new MailBodies())->publishedOf($eventId),
        ]);
    }

    /**
     * What a sending point adds to its setting: the template it holds (with what the point's own row needs of it:
     * its title, subject, last change and whether the levélkeret wraps it) and whether an act queues it. Why it
     * cannot be switched on is the switch's own answer (`ActionMailSettings::switchesOf()`). [UNAPPROVED N1176]
     *
     * @param array<string, mixed> $mail the point's setting (`ActionMailSetting::toArray()`)
     * @param list<MailBodyInfo> $bodies the event's templates
     * @param bool $editable whether the viewer may edit a used template (its `edit_url` is then null, D14)
     * @return array{template: ?array<string, mixed>, wired: bool}
     */
    private static function point(array $mail, array $bodies, bool $editable): array
    {
        $held = null;
        foreach ($bodies as $body) {
            if ($body->id === $mail['body_id']) {
                $held = $body;
            }
        }

        return [
            'template' => $held === null ? null : [
                'id' => $held->id,
                'status' => $held->status,
                'title' => $held->subject,
                'subject' => $held->subject,
                'modified' => self::time($held->modified),
                'uses_frame' => $held->usesFrame,
                'edit_url' => $editable ? $held->editUrl : null,
            ],
            'wired' => $mail['mail'] === PaymentReminder::KEY
                || (ActionMail::tryFrom((string) $mail['mail'])?->isWired() ?? false),
        ];
    }

    /**
     * `POST /events/{id}/mail/templates`: a new, empty draft template of the event, assigned to no point (the
     * screen's unassigned templates); no point's template changes and no point switches off
     * (`Api\MailTemplates::createDraft()`). Full access or the template edit action (D4). [UNAPPROVED N1184]
     *
     * @param \WP_REST_Request<array<string, mixed>> $request
     */
    public static function newUnassignedTemplate(\WP_REST_Request $request): \WP_REST_Response
    {
        $made = (new MailTemplates())->createDraft(
            (int) $request->get_param('id'),
            new UserActor(get_current_user_id())
        );

        return new \WP_REST_Response($made, 201);
    }

    /**
     * `POST /events/{id}/mail/points/{mail}/template`: a new, empty draft template for the sending point,
     * assigned to it, the point switched off (`Api\MailTemplates`). Full access or the action-mail edit
     * action (D6), like the settings abilities.
     * [UNAPPROVED N1177]
     *
     * @param \WP_REST_Request<array<string, mixed>> $request
     */
    public static function newTemplate(\WP_REST_Request $request): \WP_REST_Response
    {
        $made = (new MailTemplates())->createFor(
            (int) $request->get_param('id'),
            (string) $request->get_param('mail'),
            new UserActor(get_current_user_id())
        );

        return new \WP_REST_Response($made, 201);
    }

    /**
     * @param \WP_REST_Request<array<string, mixed>> $request
     * @throws NotFound
     */
    private static function event(\WP_REST_Request $request): Event
    {
        return (new Events())->find((int) $request->get_param('id')) ?? throw new NotFound();
    }

    /**
     * @param ?array<string, ?string> $names the members' display names by code, when the batch carries members
     * @return array<string, mixed>
     */
    private static function batchData(BatchInfo $batch, ?array $names = null): array
    {
        $data = [
            'id' => $batch->id,
            'body_id' => $batch->bodyId,
            'subject' => $batch->subject,
            'body_gone' => $batch->bodyGone,
            'created_at' => self::time($batch->createdAt),
            'created_by' => self::user($batch->createdBy),
            'queued' => $batch->queued,
            'skipped' => $batch->skipped,
        ];
        if ($batch->members !== null) {
            $data['members'] = array_map(static fn (array $member): array => [
                'code' => $member['code'],
                'name' => $names[$member['code']] ?? null,
                'outcome' => $member['outcome'],
            ], $batch->members);
        }

        return $data;
    }

    /**
     * The display name of each code, through the requesting user's held view (full access: the master view,
     * so every name; a grant holder: their held views, a name only where one lists the name column). A code
     * without a name is null. `ViewQuery::namesOf()` is called in chunks of at most its own limit.
     *
     * @param list<string> $codes
     * @return array<string, ?string>
     */
    private static function names(int $eventId, array $codes): array
    {
        if ($codes === []) {
            return [];
        }
        $actor = new UserActor(get_current_user_id());
        $access = new Access();
        $query = new ViewQuery();
        $views = $access->isFull($actor)
            ? [$access->master($actor, $eventId)]
            : $access->heldViews($actor, $eventId);
        $names = array_fill_keys($codes, null);
        foreach ($views as $view) {
            foreach (array_chunk($codes, ViewQuery::MAX_NAMES) as $chunk) {
                foreach ($query->namesOf($view, $chunk) as $code => $name) {
                    if ($name !== null) {
                        $names[$code] = $name;
                    }
                }
            }
        }

        return $names;
    }

    private static function time(?\DateTimeImmutable $time): ?string
    {
        return $time?->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME);
    }

    /** @return ?array{id: int, name: ?string} null for the system and the command line */
    private static function user(?int $id): ?array
    {
        if ($id === null) {
            return null;
        }
        $user = get_userdata($id);

        return ['id' => $id, 'name' => $user === false ? null : $user->display_name];
    }
}
