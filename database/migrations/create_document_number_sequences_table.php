<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL and MariaDB compare strings case- and accent-insensitively by default, merging
        // the counters of scopes such as "ACME" and "acme". utf8mb4_bin exists on every version.
        $exact = in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true);

        Schema::create($this->table(), function (Blueprint $table) use ($exact): void {
            $table->id();
            $scope = $table->string('scope');
            $type = $table->string('type');

            if ($exact) {
                $scope->charset('utf8mb4')->collation('utf8mb4_bin');
                $type->charset('utf8mb4')->collation('utf8mb4_bin');
            }

            $table->string('period_key');
            $table->unsignedBigInteger('last_value')->default(0);
            $table->timestamps();

            $table->unique(['scope', 'type', 'period_key'], 'document_number_sequences_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (string) config('numbering.table', 'document_number_sequences');
    }
};
