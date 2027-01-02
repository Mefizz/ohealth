<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('mis_tokens')) {
            Schema::create('mis_tokens', static function (Blueprint $table): void {
                $table->comment('eHealth OAuth tokens of the MIS client.');
                $table->id();
                $table->uuid('mis_id')->unique()->comment('MIS client ID in eHealth');
                $table->text('access_token')->comment('Encrypted');
                $table->text('refresh_token')->comment('Encrypted');
                $table->text('scope');
                $table->timestamp('authorized_at')->comment('Last sign-in of the MIS user');
                $table->timestamp('refresh_issued_at')->comment('Issue time of the current refresh token');
                $table->timestamp('issued_at')->comment('Issue time of the current access token');
                $table->timestamp('expires_at')->comment('Expiry of the current access token');
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mis_tokens');
    }
};
