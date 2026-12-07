<?php

namespace Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareCentralConnection();
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }

    protected function prepareCentralConnection(): void
    {
        $schema = Schema::connection('central');

        if (! $schema->hasTable('users')) {
            $schema->create('users', function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('email')->nullable();
                $table->string('password')->nullable();
                $table->text('role')->nullable();
                $table->string('image')->nullable();
                $table->unsignedBigInteger('formation_id')->nullable();
                $table->string('promo')->nullable();
                $table->string('field')->nullable();
                $table->string('status')->nullable();
                $table->string('wakatime_api_key')->nullable();
                $table->string('remember_token')->nullable();
                $table->timestamp('email_verified_at')->nullable();
                $table->text('two_factor_secret')->nullable();
                $table->text('two_factor_recovery_codes')->nullable();
                $table->timestamp('two_factor_confirmed_at')->nullable();
                $table->timestamps();
            });
        }

        if (! $schema->hasTable('formations')) {
            $schema->create('formations', function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('category')->nullable();
                $table->string('promo')->nullable();
                $table->string('user_id')->nullable();
                $table->string('start_time')->nullable();
                $table->string('end_time')->nullable();
                $table->boolean('is_active')->default(false);
                $table->timestamps();
            });
        }

        if (! $schema->hasTable('user_social_links')) {
            $schema->create('user_social_links', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('title');
                $table->string('url');
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
            });
        }

        DB::connection('central')->table('user_social_links')->delete();
        DB::connection('central')->table('formations')->delete();
        DB::connection('central')->table('users')->delete();
    }
}
