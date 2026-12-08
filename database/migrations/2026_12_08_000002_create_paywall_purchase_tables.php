<?php

use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Downloads\DownloadKey;
use Elcreator\aPaywall\Purchases\Entitlements;
use Elcreator\aPaywall\Purchases\PurchaseOrders;
use Elcreator\aPaywall\Support\Locks;
use Elcreator\aPaywall\Withdrawal\Consents;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable(Entitlements::TABLE)) {
            Schema::create(Entitlements::TABLE, function (Blueprint $table) {
                $table->comment('aPaywall: product rights of web users, one row per origin');
                $table->id();
                $table->unsignedInteger('user_id');
                $table->string('sku', 64);
                // order or credit
                $table->string('origin', 16);
                $table->string('order_source', 32)->default('');
                $table->string('order_id', 64)->default('');
                $table->string('environment', 8)->default('live');
                $table->unsignedBigInteger('credit_grant_id')->nullable();
                // The user group the right joined, and whether this row added the membership.
                $table->string('group_name', 191)->default('');
                $table->boolean('group_added')->default(false);
                $table->timestamp('granted_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->string('revoke_reason', 32)->default('');
                $table->unique(['user_id', 'sku', 'origin', 'order_source', 'order_id', 'environment'], 'paywall_entitlements_origin_unique');
                $table->index(['order_source', 'order_id', 'environment'], 'paywall_entitlements_order_index');
            });
        }

        if (!Schema::hasTable(PurchaseOrders::TABLE)) {
            Schema::create(PurchaseOrders::TABLE, function (Blueprint $table) {
                $table->comment('aPaywall: shop orders seen, and whether their rights were taken back for good');
                $table->string('order_source', 32);
                $table->string('order_id', 64);
                $table->string('environment', 8);
                $table->unsignedInteger('user_id')->default(0);
                // granted or revoked
                $table->string('state', 16);
                $table->string('reason', 32)->default('');
                $table->timestamp('updated_at')->nullable();
                $table->primary(['order_source', 'order_id', 'environment']);
            });
        }

        if (!Schema::hasTable(Credits::TABLE)) {
            Schema::create(Credits::TABLE, function (Blueprint $table) {
                $table->comment('aPaywall: download credits per user and period (AllowanceGranted)');
                $table->id();
                $table->string('allowance_id', 128);
                $table->unsignedInteger('user_id');
                $table->string('environment', 8)->default('live');
                $table->unique(['allowance_id', 'environment'], 'paywall_credit_grants_allowance_unique');
                $table->unsignedInteger('quantity');
                $table->unsignedInteger('spent')->default(0);
                // UTC wall time: dateTime, which no database converts to its session time zone.
                $table->dateTime('period_start')->nullable();
                $table->dateTime('period_end')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['user_id', 'period_end'], 'paywall_credit_grants_user_index');
            });
        }

        if (!Schema::hasTable(Consents::TABLE)) {
            Schema::create(Consents::TABLE, function (Blueprint $table) {
                $table->comment('aPaywall: right of withdrawal waivers given at checkout');
                $table->id();
                $table->string('order_source', 32);
                $table->string('order_id', 64);
                $table->string('environment', 8)->default('live');
                $table->unsignedInteger('user_id')->default(0);
                $table->string('text_version', 32);
                $table->unsignedSmallInteger('period_days');
                $table->text('skus');
                $table->timestamp('accepted_at')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->unique(['order_source', 'order_id', 'environment'], 'paywall_withdrawal_consents_order_unique');
            });
        }

        if (!Schema::hasTable(Locks::TABLE)) {
            Schema::create(Locks::TABLE, function (Blueprint $table) {
                $table->comment('aPaywall: rows locked to serialize changes of one membership or spend');
                $table->string('name', 96)->primary();
            });
        }

        if (!Schema::hasTable(DownloadKey::TABLE)) {
            Schema::create(DownloadKey::TABLE, function (Blueprint $table) {
                $table->comment('aPaywall: generated secrets, e.g. the download link key');
                $table->string('name', 32)->primary();
                $table->string('value', 128);
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach ([Locks::TABLE, DownloadKey::TABLE, Consents::TABLE, Credits::TABLE, PurchaseOrders::TABLE, Entitlements::TABLE] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
