<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::disableForeignKeyConstraints();

        Schema::dropIfExists('user_roles');
        Schema::dropIfExists('user_classes');
        Schema::dropIfExists('user_class');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('classes');
        Schema::dropIfExists('socials');
        Schema::dropIfExists('waka_times');

        Schema::enableForeignKeyConstraints();
    }

    public function down(): void
    {
        // These tables copied central data. The central database is the source again.
    }
};
