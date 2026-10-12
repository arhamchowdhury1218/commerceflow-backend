<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     *
     * Deliberately empty. CommerceFlow needs no starter data: sellers create
     * their own account through /api/register. This used to create a
     * "test@example.com" user with the factory's default password, and some
     * hosts (Railpack, for one) run `db:seed` on every start - which would
     * plant a login with a publicly known password in production.
     */
    public function run(): void
    {
        //
    }
}
