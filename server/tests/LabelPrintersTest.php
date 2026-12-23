<?php

use Fleetbase\Pallet\Http\Controllers\PrinterController;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\Printers;
use Fleetbase\Pallet\Support\Zpl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Label printers: the organization's list, the three labels as ZPL, and a job that goes to a
 * network printer over a socket. The "printer" here is a socket this test opens on the loopback.
 */
beforeEach(function () {
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->house = Warehouse::create(['company_uuid' => $this->company, 'name' => 'Label DC', 'code' => 'L' . Str::random(6), 'status' => 'active']);
    $this->ask   = function (array $input = []) {
        $request = Request::create('/', 'POST', $input);
        $request->setLaravelSession(app('session.store'));

        return $request;
    };
    // a refusal, as the sentence it is
    $this->why = fn ($response) => implode(' ', (array) ($response->getData(true)['errors'] ?? $response->getData(true)['error'] ?? []));
});

test('a product label is written as ZPL with its lines, a Code 128 of the SKU and its copies', function () {
    $zpl = Zpl::label('product', ['width' => 100, 'height' => 50], ['name' => 'Bracket · large', 'sku' => 'BR-100', 'lot' => 'L-7', 'expires' => 'Mar 3, 2027', 'location' => 'A-01-02', 'barcode' => 'BR-100'], 8, 3);
    expect($zpl)->toStartWith("^XA\n^CI28\n^PW800\n^LL400\n")->toEndWith("^PQ3\n^XZ")
        ->toContain('^FDBracket - large^FS')->toContain('^FDBR-100 - Lot L-7^FS')->toContain('^FDExp Mar 3, 2027 - A-01-02^FS')
        ->toContain('^BCN,')->toContain(',Y,N,N^FH^FDBR-100^FS');
    // the same label on a 300 dpi printer is the same label in more dots
    expect(Zpl::label('product', ['width' => 100, 'height' => 50], ['name' => 'Bracket'], 12))->toContain('^PW1200')->toContain('^LL600');
});

test('a retail code prints as EAN-13 or UPC-A, digit pairs start in set C, and signs ZPL reads as commands are escaped', function () {
    expect(Zpl::symbology('4006381333931'))->toBe('ean13')->and(Zpl::symbology('036000291452'))->toBe('upca')->and(Zpl::symbology('4006381333932'))->toBe('code128')->and(Zpl::symbology('SKU-1'))->toBe('code128');
    expect(Zpl::label('product', ['width' => 50, 'height' => 25], ['barcode' => '4006381333931']))->toContain('^BEN,')->toContain('^FD400638133393^FS');
    expect(Zpl::label('product', ['width' => 50, 'height' => 25], ['barcode' => '036000291452']))->toContain('^BUN,')->toContain('^FD03600029145^FS');
    expect(Zpl::label('product', ['width' => 100, 'height' => 50], ['barcode' => '12345678']))->toContain('^FH^FD>;12345678^FS');
    $odd = Zpl::label('product', ['width' => 100, 'height' => 50], ['name' => "Caret ^XA~JR under_score\nnext", 'barcode' => 'A^B>C']);
    expect($odd)->toContain('^FDCaret _5EXA_7EJR under_5Fscore next^FS')->toContain('^FDA_5EB>0C^FS')->and(substr_count($odd, '^XA'))->toBe(1);
    // a code the label cannot carry is left off, as on the drawn label
    expect(Zpl::label('product', ['width' => 100, 'height' => 50], ['name' => 'Ünïcode', 'barcode' => 'Ünï']))->not->toContain('^BC');
});

test('location and lot labels carry the code large, the corner at the right and the bars along the foot', function () {
    $location = Zpl::label('location', ['width' => 100, 'height' => 50], ['top' => 'Zone A · Pick', 'corner' => 'Shelf 2 ↑', 'code' => 'A-01-02', 'value' => 'A-01-02']);
    expect($location)->toContain('^FDZone A - Pick^FS')->toContain(',1,0,R^FH^FDShelf 2 _5E^FS')->toContain('^FDA-01-02^FS')->toContain('^BCN,');
    $lot = Zpl::labels('lot', ['width' => 100, 'height' => 60], [['top' => 'Bracket', 'corner' => 'BR-100', 'code' => 'LOT-2291', 'sub' => 'Expires Mar 3, 2027', 'value' => 'LOT-2291', 'copies' => 2], ['code' => 'LOT-2292', 'value' => null]]);
    expect(substr_count($lot, '^XA'))->toBe(2)->and($lot)->toContain('^LL480')->toContain('^FDExpires Mar 3, 2027^FS')->toContain("^PQ2\n^XZ")->toContain("^PQ1\n^XZ")->and(substr_count($lot, '^BCN,'))->toBe(1);
});

test('printers are kept for the organization, one default for each kind of label in a warehouse', function () {
    $asked = new PrinterController();
    $said  = fn ($response) => $response->getData(true);
    $first = $said($asked->store(($this->ask)(['printer' => ['name' => 'Dock Zebra', 'kind' => 'network', 'host' => '10.0.4.20', 'dpmm' => 12, 'width' => 100, 'height' => 150, 'default_for' => ['product', 'lot', 'pallet']]])))['printer'];
    expect($first)->toMatchArray(['name' => 'Dock Zebra', 'kind' => 'network', 'host' => '10.0.4.20', 'port' => 9100, 'dpmm' => 12, 'height' => 150, 'default_for' => ['product', 'lot'], 'warehouse_uuid' => null]);
    $second = $said($asked->store(($this->ask)(['printer' => ['name' => 'Office laser', 'kind' => 'browser', 'host' => 'ignored', 'default_for' => ['product'], 'warehouse_uuid' => $this->house->uuid]])))['printer'];
    expect($second)->toMatchArray(['kind' => 'browser', 'host' => null, 'port' => null, 'warehouse' => 'Label DC']);
    // each warehouse has its own default; without one of its own the organization's is used
    expect(Printers::defaultFor('product', $this->house->uuid)['name'])->toBe('Office laser')->and(Printers::defaultFor('product')['name'])->toBe('Dock Zebra')->and(Printers::defaultFor('lot', $this->house->uuid)['name'])->toBe('Dock Zebra')->and(Printers::defaultFor('location'))->toBeNull();
    $third = $said($asked->store(($this->ask)(['printer' => ['name' => 'Bench Zebra', 'kind' => 'network', 'host' => 'zebra-2.local', 'port' => 6101, 'default_for' => ['product']]])))['printer'];
    expect(Printers::defaultFor('product')['id'])->toBe($third['id'])->and(Printers::find($first['id'])['default_for'])->toBe(['lot']);
    // what cannot be a printer is refused with what to do
    foreach ([['name' => '', 'kind' => 'network', 'host' => '10.0.0.1'], ['name' => 'Dock zebra', 'kind' => 'network', 'host' => '10.0.0.1'], ['name' => 'X', 'kind' => 'network', 'host' => 'http://10.0.0.1'], ['name' => 'Y', 'kind' => 'network', 'host' => '10.0.0.1', 'port' => 70000], ['name' => 'Z', 'kind' => 'usb']] as $bad) {
        expect($asked->store(($this->ask)(['printer' => $bad]))->getStatusCode())->toBe(422);
    }
    $said($asked->update(($this->ask)(['printer' => ['name' => 'Dock Zebra 2', 'kind' => 'network', 'host' => '10.0.4.21']]), $first['id']));
    expect(Printers::find($first['id']))->toMatchArray(['name' => 'Dock Zebra 2', 'host' => '10.0.4.21', 'default_for' => []]);
    expect(array_column($said($asked->destroy($second['id']))['printers'], 'name'))->toBe(['Bench Zebra', 'Dock Zebra 2']);
    // another organization sees none of them
    session(['company' => (string) Str::uuid()]);
    expect(Printers::all())->toBe([]);
});

test('only somebody who may change settings changes the list, and anybody may print', function () {
    $made = Printers::save(['name' => 'Dock Zebra', 'kind' => 'network', 'host' => '127.0.0.1', 'port' => 9]);
    $user = (string) Str::uuid();
    DB::table('users')->insert(['uuid' => $user, 'public_id' => 'user_' . Str::random(10), 'company_uuid' => $this->company, 'name' => 'Picker', 'email' => Str::random(8) . '@pallet.test', 'created_at' => now()]);
    DB::table('company_users')->insert(['uuid' => (string) Str::uuid(), 'company_uuid' => $this->company, 'user_uuid' => $user, 'status' => 'active', 'created_at' => now()]);
    allow('update setting');
    session(['user' => $user]);
    $asked = new PrinterController();
    expect(($this->why)($asked->store(($this->ask)(['printer' => ['name' => 'Mine', 'kind' => 'browser']]))))->toContain('permission')
        ->and($asked->destroy($made['id'])->getStatusCode())->toBe(422)->and($asked->testLabel($made['id'])->getStatusCode())->toBe(422)
        ->and($asked->index(($this->ask)(['kind' => 'product']))->getData(true)['refusal'])->toContain('permission');
    expect($asked->zpl(($this->ask)(['kind' => 'lot', 'size' => ['width' => 100, 'height' => 60], 'labels' => [['code' => 'L-1', 'value' => 'L-1']]]))->getData(true)['zpl'])->toContain('^FDL-1^FS');
    allow('update setting', $user);
    expect($asked->store(($this->ask)(['printer' => ['name' => 'Mine', 'kind' => 'browser']]))->getStatusCode())->toBe(200);
});

test('a job reaches a network printer over a socket, and one that cannot be reached says so', function () {
    $server  = stream_socket_server('tcp://127.0.0.1:0', $code, $why);
    $port    = (int) Str::afterLast(stream_socket_get_name($server, false), ':');
    $printer = Printers::save(['name' => 'Loopback', 'kind' => 'network', 'host' => '127.0.0.1', 'port' => $port, 'dpmm' => 8, 'width' => 100, 'height' => 60, 'default_for' => ['lot']]);
    $asked   = new PrinterController();
    $labels  = ['kind' => 'lot', 'size' => ['width' => 100, 'height' => 60], 'labels' => [['top' => 'Bracket', 'code' => 'LOT-2291', 'value' => 'LOT-2291', 'copies' => 4]]];
    $sent    = $asked->print(($this->ask)($labels), $printer['id'])->getData(true);
    $got     = stream_get_contents($conn = stream_socket_accept($server, 2));
    fclose($conn);
    expect($sent)->toMatchArray(['printer' => 'Loopback', 'labels' => 4, 'bytes' => strlen($got)])->and($got)->toBe($asked->zpl(($this->ask)($labels + ['printer' => $printer['id']]))->getData(true)['zpl'])->and($got)->toContain('^FDLOT-2291^FS')->toContain('^PQ4');
    // the test label names the printer
    $asked->testLabel($printer['id']);
    $got = stream_get_contents($conn = stream_socket_accept($server, 2));
    fclose($conn);
    expect($got)->toContain('^FDPallet test label^FS')->toContain('^FDLoopback^FS');
    fclose($server);
    // nothing listens there any more
    $failed = $asked->print(($this->ask)($labels), $printer['id']);
    expect($failed->getStatusCode())->toBe(422)->and(($this->why)($failed))->toContain("could not reach Loopback at 127.0.0.1:{$port}")->toContain('Nothing was printed');
    // a browser printer has nothing to send to, no labels is no job, and too many is refused
    $office = Printers::save(['name' => 'Office laser', 'kind' => 'browser']);
    expect(($this->why)($asked->print(($this->ask)($labels), $office['id'])))->toContain('prints from the browser')
        ->and($asked->zpl(($this->ask)(['kind' => 'lot', 'labels' => []]))->getStatusCode())->toBe(422)
        ->and($asked->zpl(($this->ask)(['kind' => 'lot', 'labels' => [['code' => 'A', 'copies' => 2001]]]))->getStatusCode())->toBe(422)
        ->and($asked->zpl(($this->ask)(['kind' => 'pallet', 'labels' => [['code' => 'A']]]))->getStatusCode())->toBe(422);
});
