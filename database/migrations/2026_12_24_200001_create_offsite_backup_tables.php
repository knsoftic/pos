<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Off-site backups (Google Drive)
|--------------------------------------------------------------------------
| `secure_settings` — operator secrets, ENCRYPTED AT REST with the app key.
|   Deliberately NOT `platform_settings`: those are overlaid onto config on
|   every request, which is right for a brand name and wrong for a token
|   that can read and write the operator's Google Drive. A secret here is
|   read only by the one service that needs it, at the moment it needs it.
|
| `backup_runs` — every off-site run, what it did and what it could not.
|   "Did last night's backup work?" must be answerable from the admin panel,
|   not from a log file on a server nobody opens.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('secure_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->text('value')->nullable();       // encrypted cast on the model
            $table->foreignId('updated_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();
            $table->string('trigger', 20);           // scheduled | manual
            $table->string('status', 20);            // running | ok | partial | failed
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('full_file')->nullable(); // name on Drive of the whole-system archive
            $table->unsignedInteger('shops_total')->default(0);
            $table->unsignedInteger('shops_uploaded')->default(0);
            $table->unsignedBigInteger('bytes_uploaded')->default(0);
            $table->unsignedInteger('pruned')->default(0);
            $table->json('failures')->nullable();
            $table->text('message')->nullable();
            $table->foreignId('admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();

            $table->index('started_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_runs');
        Schema::dropIfExists('secure_settings');
    }
};
