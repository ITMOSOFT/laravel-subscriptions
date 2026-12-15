<?php

declare(strict_types=1);

namespace ItmoSoft\Subscriptions\Tests\Feature;

use Illuminate\Support\Facades\DB;
use ItmoSoft\Subscriptions\Models\SubscriptionBillingWebhookEvent;
use ItmoSoft\Subscriptions\Services\SubscriptionBillingManager;
use ItmoSoft\Subscriptions\Tests\TestCase;

final class WebhookInboxLeaseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--database' => 'testing']);
    }

    private function event(): SubscriptionBillingWebhookEvent
    {
        return SubscriptionBillingWebhookEvent::query()->create([
            'provider' => 'stripe',
            'event_id' => 'evt_lease_'.bin2hex(random_bytes(5)),
            'event_type' => 'setup_intent.succeeded',
            'payload' => ['id' => 'evt_lease_test'],
        ]);
    }

    public function test_only_one_worker_can_claim_an_active_webhook_lease(): void
    {
        $manager = app(SubscriptionBillingManager::class);
        $event = $this->event();

        $firstToken = $manager->claimWebhookProcessing($event);
        $secondToken = $manager->claimWebhookProcessing($event);

        self::assertIsString($firstToken);
        self::assertNotSame('', $firstToken);
        self::assertNull($secondToken);
        self::assertSame(1, $event->fresh()->processing_attempts);
    }

    public function test_expired_webhook_lease_can_be_reclaimed_and_old_owner_cannot_complete_it(): void
    {
        $manager = app(SubscriptionBillingManager::class);
        $event = $this->event();

        $firstToken = $manager->claimWebhookProcessing($event, 5);
        self::assertIsString($firstToken);

        $event->forceFill(['processing_started_at' => now()->subMinutes(6)])->save();
        $secondToken = $manager->claimWebhookProcessing($event, 5);

        self::assertIsString($secondToken);
        self::assertNotSame($firstToken, $secondToken);
        self::assertFalse($manager->completeWebhookProcessing($event, $firstToken));
        self::assertTrue($manager->completeWebhookProcessing($event, $secondToken));
        self::assertNotNull($event->fresh()->processed_at);
        self::assertNull($event->fresh()->processing_token);
        self::assertNull($event->fresh()->processing_started_at);
        self::assertSame(2, $event->fresh()->processing_attempts);
    }

    public function test_processing_lease_can_be_released_after_retryable_failure(): void
    {
        $manager = app(SubscriptionBillingManager::class);
        $event = $this->event();

        $token = $manager->claimWebhookProcessing($event);
        self::assertIsString($token);
        self::assertTrue($manager->releaseWebhookProcessing($event, $token));

        $retryToken = $manager->claimWebhookProcessing($event);
        self::assertIsString($retryToken);
        self::assertNotSame($token, $retryToken);
        self::assertSame(2, $event->fresh()->processing_attempts);
    }


    public function test_webhook_completion_rolls_back_with_the_outer_setup_transaction(): void
    {
        $manager = app(SubscriptionBillingManager::class);
        $event = $this->event();
        $token = $manager->claimWebhookProcessing($event);
        self::assertIsString($token);

        try {
            DB::transaction(function () use ($manager, $event, $token): void {
                self::assertTrue($manager->completeWebhookProcessing($event, $token));
                throw new \RuntimeException('Simulated worker failure before outer transaction commit.');
            });
            self::fail('The simulated worker failure should escape the transaction.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Simulated worker failure before outer transaction commit.', $exception->getMessage());
        }

        self::assertNull($event->fresh()->processed_at);
        self::assertSame($token, $event->fresh()->processing_token);
    }

    public function test_only_current_lease_owner_can_release_or_complete_event(): void
    {
        $manager = app(SubscriptionBillingManager::class);
        $event = $this->event();

        $token = $manager->claimWebhookProcessing($event);
        self::assertIsString($token);

        self::assertFalse($manager->releaseWebhookProcessing($event, str_repeat('0', 64)));
        self::assertFalse($manager->completeWebhookProcessing($event, str_repeat('0', 64)));
        self::assertNull($event->fresh()->processed_at);
    }
}
