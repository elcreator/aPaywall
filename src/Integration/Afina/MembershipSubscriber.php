<?php

namespace Elcreator\aPaywall\Integration\Afina;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aPaywall\Purchases\MissingGroup;
use Elcreator\aPaywall\Subscriptions\LevelGrants;
use Elcreator\aPaywall\Subscriptions\LevelMap;
use Elcreator\aPaywall\Subscriptions\MembershipContract;
use Elcreator\aPaywall\Subscriptions\UnmappedLevel;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * aFina consumer of `MembershipLevelChanged` (MembershipContract v1) for one environment: the
 * subscription source of the member's level follows the newest revision; older and repeated
 * events change nothing. Only the configured publisher counts: its revisions are one sequence.
 */
final class MembershipSubscriber implements EventSubscriberInterface
{
    public const VERSION = 'v1';

    /**
     * @param \Closure(): LevelGrants $grants
     * @param \Closure(): LevelMap $map
     */
    public function __construct(
        private readonly string $environment,
        private readonly \Closure $grants,
        private readonly \Closure $map,
        private readonly string $source = MembershipContract::SOURCE,
    ) {
    }

    public function id(): string
    {
        return EntitlementSubscriber::SOURCE . '/' . $this->environment . '/membership.' . self::VERSION;
    }

    public function eventTypes(): array
    {
        return [MembershipContract::TYPE];
    }

    public function register(SubscriptionRegistry $registry, Config $config): void
    {
        $recipients = (array) $config->get('cms.settings.aFina.minimisation.recipients', []);

        if (!isset($recipients[$this->id()])) {
            $recipients[$this->id()] = MembershipContract::MINIMISATION;
            $config->set('cms.settings.aFina.minimisation.recipients', $recipients);
        }

        $registry->register($this, '', $this->environment);
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        if ($event->event_type !== MembershipContract::TYPE || $event->source === EntitlementSubscriber::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'not_handled']);
        }

        if ($event->source !== $this->source) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_source']);
        }

        if ($event->schema_version !== MembershipContract::VERSION) {
            throw new PermanentIntegrationException(MembershipContract::TYPE . ' schema version ' . $event->schema_version
                . ' is not supported; aPaywall reads version ' . MembershipContract::VERSION . '.');
        }

        $payload = $event->payload;
        $errors = MembershipContract::errors($payload);

        if ($errors !== []) {
            $members = implode(', ', array_map(static fn (string $pointer, string $reason) => $pointer . ' ' . $reason, array_keys($errors), $errors));

            throw new PermanentIntegrationException(
                MembershipContract::TYPE . ' breaks contract v1: ' . $members . '.',
                'A payload without these members usually means the minimisation policy of ' . $this->id() . ' drops them.',
            );
        }

        if ($payload['environment'] !== $this->environment) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_environment']);
        }

        $change = MembershipContract::change($payload);

        // An obsolete delivery is discarded before its level must resolve: that code may be unmapped by now.
        if (($seen = ($this->grants)()->seen($change)) !== null) {
            return DeliveryOutcome::succeeded(['result' => $seen, 'revision' => $change->revision]);
        }

        try {
            $level = ($this->map)()->level($change->level, $change->planCode);
            $result = ($this->grants)()->applySubscription($change, $level);
        } catch (UnmappedLevel $e) {
            // A newer revision may have been applied since the check above; then this one is stale, not unmapped.
            if (($seen = ($this->grants)()->seen($change)) !== null) {
                return DeliveryOutcome::succeeded(['result' => $seen, 'revision' => $change->revision]);
            }

            throw new PermanentIntegrationException($e->getMessage(), 'Map it in aPaywall\'s subscriptions.from_levels or from_plans, then redeliver.');
        } catch (MissingGroup $e) {
            throw new PermanentIntegrationException($e->getMessage(), 'Create the level group in EVO (php artisan apaywall:check lists them), then redeliver.');
        }

        return DeliveryOutcome::succeeded(['result' => $result, 'revision' => $change->revision, 'level' => $level ?? '']);
    }
}
