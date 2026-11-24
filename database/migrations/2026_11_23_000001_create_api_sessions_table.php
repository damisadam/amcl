<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer mobile API (docs/modules/customer-api.md): opaque bearer tokens bound to a device.
 * Only SHA-256 hashes of tokens are stored. A refresh token is single-use; presenting a used one
 * revokes the whole token family (reuse detection).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_sessions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_device_id')->nullable()->constrained('user_devices')->nullOnDelete();
            $t->uuid('family');
            $t->char('access_hash', 64)->unique();
            $t->timestamp('access_expires_at');
            $t->char('refresh_hash', 64)->unique();
            $t->timestamp('refresh_expires_at');
            $t->timestamp('refreshed_at')->nullable(); // set when this session's refresh token was exchanged
            $t->timestamp('revoked_at')->nullable();
            $t->string('revoked_reason', 60)->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'revoked_at']);
            $t->index('family');
        });

        Schema::table('user_devices', function (Blueprint $t) {
            $t->string('platform', 20)->nullable()->after('label');
            $t->string('app_version', 20)->nullable()->after('platform');
            $t->string('push_token', 255)->nullable()->after('app_version');
            $t->text('biometric_public_key')->nullable()->after('push_token');
            $t->timestamp('biometric_enrolled_at')->nullable()->after('biometric_public_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_sessions');
        Schema::table('user_devices', function (Blueprint $t) {
            $t->dropColumn(['platform', 'app_version', 'push_token', 'biometric_public_key', 'biometric_enrolled_at']);
        });
    }
};
