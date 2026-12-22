<?php

use Fleetbase\Pallet\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Pallet's permissions are not installed unless a test gives somebody one, with allow()
uses(TestCase::class)->beforeEach(function () {
    peopleTables();
    // an import or export may limit the whole run
    set_time_limit(0);
    DB::table('permissions')->delete();
})->in(__DIR__);

/**
 * A request shaped like one arriving on the consumable API.
 *
 * The controller has to be bound onto the route: HasApiModelBehavior consults
 * authorization directives on every listing, and resolving those reflects on the
 * route's controller.
 */
function publicApiRequest(string $uri, string $method = 'GET', array $payload = [], ?string $controller = null): Request
{
    $request = Request::create('/pallet/v1/' . $uri, $method, $payload);
    $request->setLaravelSession(app('session.store'));

    $action = ['namespace' => '\\Fleetbase\\Pallet'];

    if ($controller) {
        $action['controller'] = $controller . '@query';
    }

    $route = new Route([$method], 'pallet/v1/' . $uri, $action);

    if ($controller) {
        $route->controller = app($controller);
    }

    $request->setRouteResolver(fn () => $route);

    return $request;
}

/**
 * The consumable API authenticates with an API credential rather than a user session.
 */
function asCompany(string $company): void
{
    session(['company' => $company, 'api_credential' => 'test-credential']);
}

function resourceArray($resource, Request $request): array
{
    return json_decode(json_encode($resource->toArray($request)), true);
}

/**
 * Every uuid-shaped key anywhere in a consumable payload, at any depth.
 *
 * The per-resource tests originally checked only top-level keys. That is why the
 * audit resource could leak product_uuid, warehouse_uuid, inventory_uuid and more
 * inside old_values/new_values/meta while the suite stayed green — the Postman
 * collection's runtime check, which regexes the whole serialised body, is what
 * actually caught it.
 */
function internalIdKeysIn($value, string $path = ''): array
{
    if (is_object($value)) {
        $value = (array) $value;
    }

    if (!is_array($value)) {
        return [];
    }

    $found = [];

    foreach ($value as $key => $item) {
        $here = $path === '' ? (string) $key : $path . '.' . $key;

        if (is_string($key) && (str_ends_with($key, '_uuid') || $key === 'uuid')) {
            $found[] = $here;
        }

        $found = array_merge($found, internalIdKeysIn($item, $here));
    }

    return $found;
}

/** The host's tables about people and what they may do, which the test database does not carry. */
function peopleTables(): void
{
    Schema::hasColumn('users', 'type') || Schema::table('users', fn ($table) => $table->string('type')->nullable());
    $tables = [
        'company_users'         => ['uuid', 'company_uuid', 'user_uuid', 'status'],
        'roles'                 => ['company_uuid', 'name', 'guard_name', 'description', 'service'],
        'permissions'           => ['name', 'guard_name', 'service'],
        'policies'              => ['_key', 'company_uuid', 'name', 'guard_name', 'description', 'service'],
        'model_has_roles'       => ['role_id', 'model_type', 'model_uuid', 'model_id'],
        'model_has_permissions' => ['permission_id', 'model_type', 'model_uuid', 'model_id'],
        'model_has_policies'    => ['policy_id', 'model_type', 'model_uuid', 'model_id'],
        'role_has_permissions'  => ['permission_id', 'role_id'],
    ];
    foreach ($tables as $name => $columns) {
        if (Schema::hasTable($name)) {
            continue;
        }
        Schema::create($name, function ($table) use ($name, $columns) {
            // the real link tables have no id of their own: one would replace the permission's id when they are joined
            match (true) {
                in_array($name, ['roles', 'permissions', 'policies']) => $table->string('id')->primary(),
                $name === 'company_users'                             => $table->increments('id'),
                default                                               => null,
            };
            foreach ($columns as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
            $table->softDeletes();
        });
    }
}

/** Give people a permission of Pallet's, written `approve purchase-order`, the way IAM does: directly on their place in the organization. */
function allow(string $permission, string ...$people): void
{
    peopleTables();
    foreach (['pallet *', "pallet {$permission}"] as $name) {
        DB::table('permissions')->where('name', $name)->exists() || DB::table('permissions')->insert(['id' => (string) Str::uuid(), 'name' => $name, 'guard_name' => 'sanctum', 'service' => 'pallet', 'created_at' => now()]);
    }
    $id = DB::table('permissions')->where('name', "pallet {$permission}")->value('id');
    foreach ($people as $person) {
        $link = DB::table('company_users')->where('user_uuid', $person)->value('uuid');
        DB::table('model_has_permissions')->insert(['permission_id' => $id, 'model_type' => Fleetbase\Models\CompanyUser::class, 'model_uuid' => $link, 'model_id' => $link, 'created_at' => now()]);
    }
}
