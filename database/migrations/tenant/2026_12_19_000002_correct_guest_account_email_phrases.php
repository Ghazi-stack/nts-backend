<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The guest "Welcome" email said an account had been created, while its link
 * opens the sign-up page. Only phrases still holding the old default text are
 * changed; a phrase the store edited is kept.
 */
return new class extends Migration
{
    private const PHRASES = [
        "For your convenience, we've created you an account on {{store}} so you can check the status of your order and checkout quicker in the future."
            => "Thank you for your order. Create an account on {{store}} with this email address so you can check the status of your order and checkout quicker in the future.",
        "To login you will need to follow the link below to nominate your password:"
            => "Follow the link below to create your account and choose a password:",
    ];

    public function up(): void
    {
        $this->replace(self::PHRASES);
    }

    public function down(): void
    {
        $this->replace(array_flip(self::PHRASES));
    }

    private function replace(array $phrases): void
    {
        $schema = Schema::connection('tenant');
        if (!$schema->hasTable('transactional_email_phrases') || !$schema->hasTable('transactional_email_templates')) {
            return;
        }

        foreach ($phrases as $from => $to) {
            DB::connection('tenant')->table('transactional_email_phrases')
                ->whereIn('template_id', fn ($query) => $query->select('id')
                    ->from('transactional_email_templates')
                    ->where('key', 'guest_account_created'))
                ->where('phrase_value', $from)
                ->update(['phrase_value' => $to, 'updated_at' => now()]);
        }
    }
};
