<?php

use Fleetbase\Pallet\Http\Controllers\WarehouseDocumentController;
use Fleetbase\Pallet\Http\Middleware\RequirePermission;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\Access;
use Fleetbase\Pallet\Support\Fulfilment;
use Fleetbase\Pallet\Support\Printers;
use Fleetbase\Pallet\Support\Recalls;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * What only runs once Pallet's permissions are installed. `Access::isInstalled()` is false in
 * every other test, so these paths were never run: the warehouse document walked its abilities
 * by value and answered 500 in a real organisation.
 */
beforeEach(function () {
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->document  = new WarehouseDocumentController();
    $this->warehouse = Warehouse::create(['company_uuid' => $this->company, 'name' => 'SDC', 'code' => 'W' . Str::random(6), 'status' => 'active', 'type' => 'standard']);
    // the document's own queries are written for MySQL; the test database is SQLite
    $pdo = DB::connection()->getPdo();
    if (method_exists($pdo, 'sqliteCreateFunction')) {
        $pdo->sqliteCreateFunction('greatest', fn (...$values) => max($values), -1);
        $pdo->sqliteCreateFunction('date_format', fn ($value, $format) => $value === null ? null : date(strtr($format, ['%Y' => 'Y', '%m' => 'm', '%d' => 'd', '%H' => 'H', '%i' => 'i', '%s' => 's']), strtotime($value)), 2);
    }
    Schema::hasTable('comments') || Schema::create('comments', function ($table) {
        $table->increments('id');
        foreach (['uuid', 'public_id', 'company_uuid', 'author_uuid', 'parent_comment_uuid', 'subject_uuid', 'subject_type'] as $column) {
            $table->string($column, 191)->nullable();
        }
        $table->text('content')->nullable();
        $table->json('meta')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    $this->person    = function (string $name) {
        $uuid = (string) Str::uuid();
        DB::table('users')->insert(['uuid' => $uuid, 'public_id' => 'user_' . Str::random(10), 'company_uuid' => $this->company, 'name' => $name, 'email' => Str::random(8) . '@pallet.test', 'created_at' => now()]);
        DB::table('company_users')->insert(['uuid' => (string) Str::uuid(), 'company_uuid' => $this->company, 'user_uuid' => $uuid, 'status' => 'active', 'created_at' => now()]);

        return $uuid;
    };
});

test('the warehouse document answers with permissions installed, and says what this person may do by ability', function () {
    $picker = ($this->person)('Picker');
    allow('view warehouse', $picker);
    allow('pick sales-order', $picker);
    session(['user' => $picker]);
    expect(Access::isInstalled())->toBeTrue();

    $response = $this->document->show($this->warehouse->uuid);
    expect($response->getStatusCode())->toBe(200, (string) $response->getContent());

    $can = $response->getData(true)['can'];
    expect(array_keys($can))->toBe(array_keys(Warehouses::ABILITIES))
        ->and($can['see'])->toBeTrue()
        ->and($can['pick'])->toBeTrue()
        ->and($can['adjust'])->toBeFalse()
        ->and($can['structure'])->toBeFalse()
        ->and($can['rules'])->toBeFalse();
});

test('every ability of a warehouse names a permission Pallet has', function () {
    // the five every resource has, and the ones Pallet adds to a resource
    $standard = ['create', 'update', 'delete', 'view', 'list'];
    foreach (Warehouses::ABILITIES as $ability => $permission) {
        [$action, $resource] = explode(' ', $permission);
        expect(in_array($action, $standard, true) || Access::isAction($action, $resource))->toBeTrue("{$ability} asks for “{$permission}”, which is not in Pallet's permissions");
    }
});

test('the other pages of a warehouse answer with permissions installed', function (string $page) {
    $viewer = ($this->person)('Viewer');
    allow('view warehouse', $viewer);
    session(['user' => $viewer]);
    $ask = Request::create('/', 'GET');
    $ask->setLaravelSession(app('session.store'));

    $response = match ($page) {
        'structure', 'form', 'links', 'defaultInfo' => $this->document->{$page}($this->warehouse->uuid),
        'counts', 'map'                             => $this->document->{$page}(),
        'table'                                     => $this->document->table($ask),
        default                                     => $this->document->{$page}($ask, $this->warehouse->uuid),
    };
    expect($response->getStatusCode())->toBe(200, (string) $response->getContent());
})->with(['structure', 'stock', 'stockSummary', 'flow', 'activity', 'performance', 'form', 'links', 'defaultInfo', 'table', 'counts', 'map']);

test('a change to a warehouse is refused without the permission and saved with it, once permissions are installed', function () {
    [$viewer, $manager] = [($this->person)('Viewer'), ($this->person)('Manager')];
    allow('view warehouse', $viewer, $manager);
    allow('update warehouse', $manager);
    $ask = function (array $input) {
        $request = Request::create('/', 'PUT', $input);
        $request->setLaravelSession(app('session.store'));

        return $request;
    };

    session(['user' => $viewer]);
    $refused = $this->document->update($ask(['name' => 'North']), $this->warehouse->uuid);
    expect($refused->getStatusCode())->toBeGreaterThanOrEqual(400)->and($this->warehouse->fresh()->name)->toBe('SDC');

    session(['user' => $manager]);
    $saved = $this->document->update($ask(['name' => 'North']), $this->warehouse->uuid);
    expect($saved->getStatusCode())->toBe(200, (string) $saved->getContent())->and($this->warehouse->fresh()->name)->toBe('North');
});

test('the shared refusals answer with permissions installed', function () {
    $person = ($this->person)('Pat');
    allow('view warehouse', $person);
    session(['user' => $person]);

    expect(Fulfilment::refusal('pick sales-order'))->toContain('do not have permission to pick sales orders')
        ->and(Printers::refusal())->toContain('do not have permission')
        ->and(Recalls::refusal())->toContain('do not have permission')
        ->and(fn () => Printers::mayManage())->toThrow(RuntimeException::class);

    allow('pick sales-order', $person);
    allow(Printers::MANAGE, $person);
    allow(Recalls::RIGHT, $person);
    expect(Fulfilment::refusal('pick sales-order'))->toBeNull()->and(Printers::refusal())->toBeNull()->and(Recalls::refusal())->toBeNull();
});

test('the console middleware refuses and lets through by permission, once permissions are installed', function () {
    $person = ($this->person)('Pat');
    allow('view warehouse', $person);
    session(['user' => $person]);
    $through = function (string $method, string $path) {
        $request = Request::create("/pallet/int/v1/{$path}", $method);
        $request->setLaravelSession(app('session.store'));

        return (new RequirePermission())->handle($request, fn () => response()->json(['ok' => true]))->getStatusCode();
    };

    expect($through('GET', "warehouses/{$this->warehouse->uuid}/document"))->toBe(200)
        ->and($through('POST', 'stock-adjustments'))->toBe(403);
});
