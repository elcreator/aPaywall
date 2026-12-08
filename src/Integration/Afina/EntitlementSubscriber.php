<?php

namespace Elcreator\aPaywall\Integration\Afina;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Delivery\RetryableIntegrationException;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Events\PaymentCaptured;
use Elcreator\aFina\Finance\Events\PaymentRefunded;
use Elcreator\aPaywall\Purchases\GrantReport;
use Elcreator\aPaywall\Purchases\MissingGroup;
use Elcreator\aPaywall\Purchases\OrderPolicy;
use Elcreator\aPaywall\Purchases\PurchaseReconciler;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * aFina consumer of one environment: grants the products of fully paid orders and takes them back
 * on refund, cancellation or deletion (modelled on aVoucher's GiftCardSubscriber).
 *
 * Every event only names orders; each order is read again from the shop and reconciled, so
 * duplicates and late or reordered events change nothing. `PaymentRefunded` revokes the order's
 * rights even when the shop still reports it paid. Receipts carry counts only.
 */
final class EntitlementSubscriber implements EventSubscriberInterface
{
    public const SOURCE = 'apaywall';
    public const VERSION = 'v1';

    /** aFina order events (OrderIngest) that report an order's statuses. */
    public const ORDER_EVENTS = ['OrderCreated', 'OrderUpdated'];

    /**
     * Minimisation policy: the order link and ledger kind of a payment, the source, id and statuses
     * of an order event. Amounts, provider data, contacts and lines stay out. LB-EU-GDPR-MINIMISATION.
     */
    public const MINIMISATION = [
        'mode' => 'allowlist',
        'allow' => ['/allocations/*/commerce_source', '/allocations/*/order_local_id', '/ledger_kind', '/environment',
            '/source', '/local_id', '/payment_status', '/status', '/deleted'],
        'mask' => [],
    ];

    /** @param \Closure(): PurchaseReconciler $reconciler */
    public function __construct(
        private readonly string $environment,
        private readonly OrderPolicy $policy,
        private readonly OrderLoader $orders,
        private readonly \Closure $reconciler,
    ) {
    }

    public function id(): string
    {
        return self::SOURCE . '/' . $this->environment . '/entitlements.' . self::VERSION;
    }

    public function eventTypes(): array
    {
        return [PaymentCaptured::TYPE, PaymentRefunded::TYPE, ...self::ORDER_EVENTS];
    }

    /** Subscribes this consumer and installs its minimisation policy unless the operator set one for the id. */
    public function register(SubscriptionRegistry $registry, Config $config): void
    {
        // The whole map is written: consumer ids contain dots, which config keys would split.
        $recipients = (array) $config->get('cms.settings.aFina.minimisation.recipients', []);

        if (!isset($recipients[$this->id()])) {
            $recipients[$this->id()] = self::MINIMISATION;
            $config->set('cms.settings.aFina.minimisation.recipients', $recipients);
        }

        $registry->register($this, '', $this->environment);
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        $payload = $event->payload;

        if ($event->source === self::SOURCE || !in_array($event->event_type, $this->eventTypes(), true)) {
            return DeliveryOutcome::succeeded(['skipped' => 'not_handled']);
        }

        $isOrderEvent = in_array($event->event_type, self::ORDER_EVENTS, true);

        // Without the policy the observe view drops the order link: nothing could be granted or revoked.
        if (!array_key_exists($isOrderEvent ? 'payment_status' : 'ledger_kind', $payload)) {
            throw new PermanentIntegrationException(
                'MINIMISATION_POLICY_MISSING: aPaywall received the observe-only view without the order link.',
                'Remove the operator minimisation entry for ' . $this->id() . ' or allow the members of EntitlementSubscriber::MINIMISATION, then redeliver.',
            );
        }

        if (($payload['environment'] ?? 'live') !== $this->environment) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_environment']);
        }

        if ($isOrderEvent) {
            // Ids of another order source mean nothing to the bound order provider.
            if ((string) ($payload['source'] ?? $event->source) !== $this->policy->source) {
                return DeliveryOutcome::succeeded(['skipped' => 'other_source']);
            }

            $orderId = (string) ($payload['local_id'] ?? $event->source_entity_id);

            return $this->outcome($orderId === '' ? [] : [$orderId], false);
        }

        $orderIds = [];

        foreach ((array) ($payload['allocations'] ?? []) as $allocation) {
            if (is_array($allocation) && (string) ($allocation['commerce_source'] ?? '') === $this->policy->source
                && (string) ($allocation['order_local_id'] ?? '') !== '') {
                $orderIds[(string) $allocation['order_local_id']] = (string) $allocation['order_local_id'];
            }
        }

        return $this->outcome(array_values($orderIds), $event->event_type === PaymentRefunded::TYPE);
    }

    /** @param list<string> $orderIds */
    private function outcome(array $orderIds, bool $refund): DeliveryOutcome
    {
        if ($orderIds === []) {
            return DeliveryOutcome::succeeded(['skipped' => 'no_order']);
        }

        $reconciler = ($this->reconciler)();
        $report = null;

        foreach ($orderIds as $orderId) {
            try {
                $one = $refund
                    ? $reconciler->refunded($this->policy->source, $orderId, $this->environment)
                    : $this->reconcile($reconciler, $orderId);
            } catch (MissingGroup $e) {
                throw new PermanentIntegrationException($e->getMessage(), 'Create the group or fix `products` in the aPaywall configuration, then redeliver.', $e);
            }

            $report = $report === null ? $one : $report->plus($one);
        }

        return DeliveryOutcome::succeeded($report->receipt());
    }

    private function reconcile(PurchaseReconciler $reconciler, string $orderId): GrantReport
    {
        try {
            $order = $this->orders->load($orderId);
        } catch (OrderSourceMissing $e) {
            throw new PermanentIntegrationException($e->getMessage(), 'Install or enable the order source, then redeliver.', $e);
        } catch (\Throwable $e) {
            throw new RetryableIntegrationException("Order {$orderId} could not be read; it is retried.", null, $e);
        }

        // An order the shop no longer has keeps no rights.
        if ($order === null) {
            return $reconciler->refunded($this->policy->source, $orderId, $this->environment);
        }

        if ($order->environment !== $this->environment) {
            throw new PermanentIntegrationException("Order {$orderId} is a {$order->environment} order, the event is {$this->environment}.");
        }

        return $reconciler->apply($order);
    }
}
