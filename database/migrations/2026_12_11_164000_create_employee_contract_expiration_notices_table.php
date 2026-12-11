<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employee_contract_expiration_notices')) {
            return;
        }

        Schema::create('employee_contract_expiration_notices', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_contract_id');
            $table->string('stage'); // one_month
            $table->timestamp('notified_at')->useCurrent();

            $table->unique(['employee_contract_id', 'stage'], 'ece_notices_contract_stage_unique');
            $table->index('stage');

            if (Schema::hasTable('employee_contracts')) {
                $table->foreign('employee_contract_id', 'ece_notices_contract_fk')
                    ->references('id')
                    ->on('employee_contracts')
                    ->cascadeOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_contract_expiration_notices');
    }
};
