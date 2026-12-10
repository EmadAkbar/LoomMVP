<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // active | suspended. Suspended accounts cannot log in or call the API.
            $table->string('status')->default('active')->index()->after('password');
            $table->timestamp('suspended_at')->nullable()->after('status');
            $table->string('suspension_reason')->nullable()->after('suspended_at');
            $table->timestamp('last_login_at')->nullable()->after('suspension_reason');
            $table->string('last_login_ip', 45)->nullable()->after('last_login_at');
            $table->timestamp('last_active_at')->nullable()->index()->after('last_login_ip');
            $table->timestamp('password_changed_at')->nullable()->after('last_active_at');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
            $table->dropIndex(['status']);
            $table->dropIndex(['last_active_at']);
            $table->dropColumn([
                'status',
                'suspended_at',
                'suspension_reason',
                'last_login_at',
                'last_login_ip',
                'last_active_at',
                'password_changed_at',
            ]);
        });
    }
};
