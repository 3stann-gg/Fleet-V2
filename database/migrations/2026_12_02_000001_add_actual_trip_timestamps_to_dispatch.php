<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['started_at', 'arrived_at', 'completed_at'];

    public function up(): void
    {
        $existing = array_column(Schema::getColumns('dispatch'), null, 'name');
        $connection = Schema::getConnection();
        $expectedType = $connection->getDriverName() === 'sqlite' ? 'datetime' : 'timestamp';
        $automaticallyUpdated = [];
        if ($expectedType === 'timestamp' && array_intersect(array_keys($existing), self::COLUMNS) !== []) {
            $automaticallyUpdated = $connection->table('information_schema.columns')
                ->where('table_schema', $connection->getDatabaseName())->where('table_name', $connection->getTablePrefix().'dispatch')
                ->whereIn('column_name', self::COLUMNS)->where('extra', 'like', '%on update%')
                ->pluck('column_name')->all();
        }
        $missing = [];
        foreach (self::COLUMNS as $name) {
            $column = $existing[$name] ?? null;
            if ($column === null) {
                $missing[] = $name;
            } elseif ($column['type_name'] !== $expectedType || ! $column['nullable']
                || ! in_array($column['default'], [null, 'NULL'], true) || $column['generation'] !== null
                || in_array($name, $automaticallyUpdated, true)) {
                throw new RuntimeException("Existing dispatch.{$name} is incompatible with actual trip timestamps.");
            }
        }

        if ($missing === []) {
            return;
        }

        Schema::table('dispatch', function (Blueprint $table) use ($missing): void {
            foreach ($missing as $name) {
                $table->timestamp($name)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('dispatch', fn (Blueprint $table) => $table->dropColumn(self::COLUMNS));
    }
};
