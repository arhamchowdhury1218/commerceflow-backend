<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Business::$casts now encrypts facebook_page_token. Rows saved before that
 * hold the raw token, which the cast can't read, so encrypt them in place.
 *
 * Uses the query builder (not the model) so the cast doesn't interfere, and
 * skips values that already decrypt, so running it twice is harmless.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ($this->rowsWithToken() as $row) {
            if ($this->isEncrypted($row->facebook_page_token)) {
                continue;
            }

            DB::table('businesses')
                ->where('id', $row->id)
                ->update(['facebook_page_token' => Crypt::encryptString($row->facebook_page_token)]);
        }
    }

    public function down(): void
    {
        foreach ($this->rowsWithToken() as $row) {
            if (!$this->isEncrypted($row->facebook_page_token)) {
                continue;
            }

            DB::table('businesses')
                ->where('id', $row->id)
                ->update(['facebook_page_token' => Crypt::decryptString($row->facebook_page_token)]);
        }
    }

    private function rowsWithToken()
    {
        return DB::table('businesses')
            ->select('id', 'facebook_page_token')
            ->whereNotNull('facebook_page_token')
            ->where('facebook_page_token', '!=', '')
            ->get();
    }

    private function isEncrypted(string $value): bool
    {
        try {
            Crypt::decryptString($value);
            return true;
        } catch (DecryptException) {
            return false;
        }
    }
};
