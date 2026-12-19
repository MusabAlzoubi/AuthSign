<?php

declare(strict_types=1);

use AuthSign\Issuer\FormFields;

test('form fields: arrays become "Array" without a PHP warning; strings pass unchanged (QA-SV-04)', function (): void {
    $warnings = 0;
    set_error_handler(static function () use (&$warnings): bool { $warnings++; return true; });
    try {
        $out = FormFields::normalise([
            'grant_type' => ['client_credentials'],
            'scope' => ['a' => ['b' => 'c']],
            'client_id' => 'app-one',
            'n' => 5,
            'nil' => null,
        ]);
        assertSame('Array', FormFields::value(['x']));
        assertSame('', FormFields::value(null));
    } finally {
        restore_error_handler();
    }
    assertSame(0, $warnings, 'no warning raised');
    assertSame(['grant_type' => 'Array', 'scope' => 'Array', 'client_id' => 'app-one', 'n' => '5', 'nil' => ''], $out);
});
