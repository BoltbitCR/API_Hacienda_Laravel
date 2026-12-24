<?php

use Tests\Parity\GoldenFixture;

use function App\Services\Xml\Legacy\_monto5;

/**
 * Pasar el monto por flotante movía su último decimal (99999999999.99000 salía
 * 99999999999.99001) y la suma de los medios dejaba de dar el TotalComprobante.
 */
test('TotalMedioPago sale con los mismos decimales que llegó', function (string $golden) {
    $params = array_merge(GoldenFixture::all()[$golden]->params, [
        'medios_pago' => json_encode([
            ['tipoMedioPago' => '01', 'totalMedioPago' => '99999999999.99000'],
            ['tipoMedioPago' => '02', 'totalMedioPago' => '0.00001'],
        ]),
    ]);

    $body = json_decode($this->call('POST', '/api.php', $params)->getContent(), true) ?? [];
    expect($body['resp']['xml'] ?? null)->not->toBeNull(json_encode($body));

    preg_match_all('~<TotalMedioPago>([^<]+)</TotalMedioPago>~', base64_decode($body['resp']['xml']), $montos);

    expect($montos[1])->toBe(['99999999999.99000', '0.00001']);
})->with([
    'genxml-fe-full',
    'genxml-nc-full',
    'genxml-nd-full',
    'genxml-te-con-receptor',
    'genxml-fec',
    'genxml-fee',
]);

test('completa los decimales y deja igual lo que ya pasaba por number_format', function () {
    expect(_monto5('1130'))->toBe('1130.00000')
        ->and(_monto5('1130.5'))->toBe('1130.50000')
        ->and(_monto5('1.123456'))->toBe('1.12346')
        ->and(_monto5(1130.5))->toBe('1130.50000')
        ->and(_monto5('1e3'))->toBe('1000.00000')
        ->and(_monto5('-2.5'))->toBe('-2.50000')
        ->and(_monto5('007.5'))->toBe('7.50000');
});
