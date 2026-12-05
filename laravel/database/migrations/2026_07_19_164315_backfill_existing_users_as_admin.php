<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Before the is_admin flag existed, every user had full dashboard access,
     * so users that already exist at this point were all de-facto admins.
     * Preserve that so adding the flag doesn't lock the existing admin out.
     */
    public function up(): void
    {
        DB::table('users')->update(['is_admin' => true]);
    }

    public function down(): void
    {
        // No-op: we cannot know which users were non-admins beforehand.
    }
};
