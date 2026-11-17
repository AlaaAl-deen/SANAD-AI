<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_roles', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
            $table->primary(['user_id', 'role_id'], 'account_roles_primary');
            $table->foreign('user_id', 'account_roles_user_id_foreign')
                ->references('id')->on('users')->restrictOnDelete();
            $table->foreign('role_id', 'account_roles_role_id_foreign')
                ->references('id')->on('roles')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_roles');
    }
};
