<?php

namespace Elcreator\aPaywall\Integration\Afina;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aPaywall\Credits\AllowanceContract;
use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Credits\RevocationContract;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * aFina consumer of `AllowanceGranted` (AllowanceContract v1) for one environment: adds download
 * credits once per `allowance_id`, and of `AllowanceRevoked` (RevocationContract v1): takes back the unused part
 * of a grant once per (`allowance_id`, `revision`). Other allowance kinds are skipped.
 */
final class AllowanceSubscriber implements EventSubscriberInterface
{
    public const VERSION = 'v1';

    /** @param \Closure(): Credits $credits */
    public function __construct(
        private readonly string $environment,
        private readonly string $allowance,
        private readonly \Closure $credits,
    ) {
    }

    public function id(): string
    {
        return EntitlementSubscriber::SOURCE . '/' . $this->environment . '/credits.' . self::VERSION;
    }

    public function eventTypes(): array
    {
        return [AllowanceContract::TYPE, RevocationContract::TYPE];
    }

    public function register(SubscriptionRegistry $registry, Config $config): void
    {
        $recipients = (array) $config->get('cms.settings.aFina.minimisation.recipients', []);

        if (!isset($recipients[$this->id()])) {
            $recipients[$this->id()] = AllowanceContract::MINIMISATION;
            $config->set('cms.settings.aFina.minimisation.recipients', $recipients);
        }

        $registry->register($this, '', $this->environment);
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        if ($event->event_type === RevocationContract::TYPE && $event->source !== EntitlementSubscriber::SOURCE) {
            return $this->revoke($event);
        }

        if (!in_array($event->event_type, [AllowanceContract::TYPE, RevocationContract::TYPE], true) || $event->source === EntitlementSubscriber::SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'not_handled']);
        }

        $payload = $event->payload;

        // The contract first: a payload without a member (environment included) is never acknowledged as skipped.
        if ($event->schema_version !== AllowanceContract::VERSION) {
            throw new PermanentIntegrationException('AllowanceGranted schema version ' . $event->schema_version . ' is not supported; aPaywall reads version ' . AllowanceContract::VERSION . '.');
        }

        $errors = AllowanceContract::errors($payload);

        if ($errors !== []) {
            $members = implode(', ', array_map(static fn (string $pointer, string $reason) => $pointer . ' ' . $reason, array_keys($errors), $errors));

            throw new PermanentIntegrationException(
                'AllowanceGranted breaks contract v1: ' . $members . '.',
                'A payload without these members usually means the minimisation policy of ' . $this->id() . ' drops them.',
            );
        }

        if ($payload['environment'] !== $this->environment) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_environment']);
        }

        if ($payload['allowance'] !== $this->allowance) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_allowance']);
        }

        $new = ($this->credits)()->grant(AllowanceContract::grant($payload));

        return DeliveryOutcome::succeeded($new ? ['granted' => (int) $payload['quantity']] : ['existing' => 1]);
    }

    private function revoke(IntegrationEvent $event): DeliveryOutcome
    {
        $payload = $event->payload;

        if ($event->schema_version !== RevocationContract::VERSION) {
            throw new PermanentIntegrationException('AllowanceRevoked schema version ' . $event->schema_version . ' is not supported; aPaywall reads version ' . RevocationContract::VERSION . '.');
        }

        $errors = RevocationContract::errors($payload);

        if ($errors !== []) {
            $members = implode(', ', array_map(static fn (string $pointer, string $reason) => $pointer . ' ' . $reason, array_keys($errors), $errors));

            throw new PermanentIntegrationException(
                'AllowanceRevoked breaks contract v1: ' . $members . '.',
                'A payload without these members usually means the minimisation policy of ' . $this->id() . ' drops them.',
            );
        }

        if ($payload['environment'] !== $this->environment) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_environment']);
        }

        if ($payload['allowance'] !== $this->allowance) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_allowance']);
        }

        $revocation = RevocationContract::revocation($payload);
        $credits = ($this->credits)();
        $outcome = $credits->revoke($revocation);

        // The history lane is unordered: keep it in aPaywall's storage; the grant applies it on arrival.
        if ($outcome['result'] === Credits::NO_GRANT) {
            $credits->holdRevocation($revocation);

            return DeliveryOutcome::succeeded(['result' => Credits::PENDING_RESULT, 'asked' => $outcome['asked'], 'revoked' => 0]);
        }

        return DeliveryOutcome::succeeded(['result' => $outcome['result'], 'asked' => $outcome['asked'], 'revoked' => $outcome['revoked']]);
    }
}
