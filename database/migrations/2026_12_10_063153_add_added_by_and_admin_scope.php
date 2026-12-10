<?php

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // null = self registered. The role is stored as it was at creation time,
            // so the label survives later role changes or the creator being deleted.
            $table->foreignId('added_by_id')->nullable()->after('remember_token')
                ->constrained('users')->nullOnDelete();
            $table->string('added_by_role')->nullable()->after('added_by_id');

            // Only meaningful for the admin role: all | assigned.
            $table->string('admin_scope')->default('all')->after('added_by_role');
        });

        // Members an admin with scope "assigned" may manage (besides those they added).
        Schema::create('admin_member', function (Blueprint $table) {
            $table->id();
            $table->foreignId('admin_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('assigned_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['admin_id', 'member_id']);
            $table->index('member_id');
        });

        // Picks up the new users.create permission.
        (new RolesAndPermissionsSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_member');

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('added_by_id');
            $table->dropColumn(['added_by_role', 'admin_scope']);
        });
    }
};
