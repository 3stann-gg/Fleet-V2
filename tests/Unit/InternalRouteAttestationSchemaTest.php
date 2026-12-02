<?php

use App\Services\InternalRouteAttestationSchema;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Builder;

it('validates attestation schema metadata without requiring MySQL integer display formatting', function (
    string $driver, string $bigint, bool $valid, ?string $drift = null,
): void {
    $schema = Mockery::mock(Builder::class);
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getSchemaBuilder')->andReturn($schema);
    $connection->shouldReceive('getDriverName')->andReturn($driver);
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('getDatabaseName')->andReturn('isolated_test');
    $connection->shouldReceive('selectOne')->andReturn((object) ['engine' => 'InnoDB']);
    $connection->shouldReceive('scalar')->with('SELECT @@foreign_key_checks', [], false)->andReturn(1);
    $schema->shouldReceive('hasTable')->with(InternalRouteAttestationSchema::TABLE)->andReturnTrue();
    $schema->shouldNotReceive('table');

    $types = [
        'id' => $bigint, 'route_plan_id' => $bigint, 'reservation_id' => $bigint,
        'route_estimate_provenance_id' => $bigint, 'estimate_revision' => $bigint, 'attested_by_user_id' => $bigint,
        'route_snapshot_hash' => 'char(64)', 'measurement_method' => 'varchar(40)',
        'verification_notes' => 'text', 'same_campus_confirmed' => 'tinyint(1)',
        'attested_at_utc' => 'datetime(6)', 'created_at' => 'timestamp(6)', 'updated_at' => 'timestamp(6)',
    ];
    if ($drift === 'missing column') {
        unset($types['estimate_revision']);
    }
    $columns = [];
    foreach ($types as $name => $type) {
        $columns[] = [
            'name' => $name, 'type' => $type, 'auto_increment' => $name === 'id',
            'nullable' => in_array($name, ['attested_by_user_id', 'created_at', 'updated_at'], true)
                || ($drift === 'nullable revision' && $name === 'estimate_revision'),
        ];
    }
    $schema->shouldReceive('getColumns')->with(InternalRouteAttestationSchema::TABLE)->andReturn($columns);
    $schema->shouldReceive('getIndexes')->with(InternalRouteAttestationSchema::TABLE)->andReturn([
        ['name' => 'primary', 'columns' => ['id'], 'primary' => true, 'unique' => true],
        ['name' => 'ir_att_route_rev_uq', 'columns' => ['route_plan_id', 'estimate_revision'], 'primary' => false, 'unique' => $drift !== 'nonunique revision'],
        ['name' => 'ir_att_provenance_uq', 'columns' => ['route_estimate_provenance_id'], 'primary' => false, 'unique' => true],
        ['name' => 'ir_att_reservation_idx', 'columns' => ['reservation_id'], 'primary' => false, 'unique' => false],
        ['name' => 'ir_att_actor_idx', 'columns' => ['attested_by_user_id'], 'primary' => false, 'unique' => false],
    ]);
    $foreignKeys = [];
    foreach ([
        'ir_att_route_fk' => ['route_plan_id', 'route_plans', $drift === 'cascading route' ? 'cascade' : 'restrict'],
        'ir_att_reservation_fk' => ['reservation_id', 'reservations', 'restrict'],
        'ir_att_provenance_fk' => ['route_estimate_provenance_id', 'route_estimate_provenances', 'restrict'],
        'ir_att_actor_fk' => ['attested_by_user_id', 'users', 'set null'],
    ] as $name => [$column, $table, $onDelete]) {
        $foreignKeys[] = [
            'name' => $name, 'columns' => [$column], 'foreign_schema' => 'isolated_test', 'foreign_table' => $table,
            'foreign_columns' => ['id'], 'on_delete' => $onDelete, 'on_update' => 'restrict',
        ];
    }
    $schema->shouldReceive('getForeignKeys')->with(InternalRouteAttestationSchema::TABLE)->andReturn($foreignKeys);

    $validator = new InternalRouteAttestationSchema;
    expect($validator->installed($connection))->toBe($valid);
    if ($valid) {
        $validator->repair($connection);
    } else {
        expect(fn () => $validator->repair($connection))->toThrow(UnexpectedValueException::class);
    }
})->with([
    'MySQL 8' => ['mysql', 'bigint unsigned', true],
    'MariaDB 11.8' => ['mariadb', 'bigint(20) unsigned', true],
    'MariaDB through mysql driver' => ['mysql', 'bigint(20) unsigned', true],
    'explicit display width' => ['mariadb', 'bigint(12) unsigned', true],
    'signed' => ['mariadb', 'bigint(20)', false],
    'incorrect family' => ['mariadb', 'int(20) unsigned', false],
    'missing width digits' => ['mariadb', 'bigint() unsigned', false],
    'extra modifier' => ['mariadb', 'bigint(20) unsigned zerofill', false],
    'column missing' => ['mariadb', 'bigint(20) unsigned', false, 'missing column'],
    'nullable revision' => ['mariadb', 'bigint(20) unsigned', false, 'nullable revision'],
    'nonunique revision' => ['mariadb', 'bigint(20) unsigned', false, 'nonunique revision'],
    'cascading route' => ['mariadb', 'bigint(20) unsigned', false, 'cascading route'],
]);
