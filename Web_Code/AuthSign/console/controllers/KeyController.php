<?php

declare(strict_types=1);

namespace console\controllers;

use common\components\AuthSign;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Signing keys.
 *
 *   ./yii key/generate --out=/run/secrets/authsign-key.pem
 *       New ES256 key, registered as "next" (published in the JWKS so guards learn
 *       it before it signs). The private PEM is written to --out (mode 0600, never
 *       overwritten); without --out it goes to stdout. The kid is printed.
 *       Then: set AUTH_SIGNING_KEY(_FILE) + AUTH_SIGNING_KID on every api node,
 *       redeploy, and activate the key in the dashboard.
 *   ./yii key/list
 */
final class KeyController extends Controller
{
    /** @var string file to write the private PEM to (0600; refused if it exists) */
    public $out = '';

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'generate' ? ['out'] : []);
    }

    public function actionGenerate(): int
    {
        if ($this->out !== '' && (file_exists($this->out) || is_link($this->out))) {
            $this->stderr("Refusing to overwrite {$this->out}.\n");

            return ExitCode::CANTCREAT;
        }
        $res = $this->authsign()->adminService()->generateKey('console');
        if ($this->out === '') {
            $this->stdout($res['private_pem']);
            $this->stderr("kid: {$res['kid']} (registered as next)\n");

            return ExitCode::OK;
        }
        $old = umask(0077);
        $fh = @fopen($this->out, 'x');
        umask($old);
        if ($fh === false || fwrite($fh, $res['private_pem']) === false) {
            $this->stderr("Could not write {$this->out}. The key {$res['kid']} is registered as next; delete it in the dashboard.\n");

            return ExitCode::CANTCREAT;
        }
        fclose($fh);
        @chmod($this->out, 0600);
        $this->stdout("kid: {$res['kid']} (registered as next)\nprivate key written to {$this->out} (0600)\n");

        return ExitCode::OK;
    }

    public function actionList(): int
    {
        foreach ($this->authsign()->adminService()->listKeys() as $k) {
            $this->stdout(sprintf("%-28s %-8s created %s%s\n", $k['kid'], $k['status'], gmdate('Y-m-d H:i', (int) $k['created_at']), !empty($k['retired_at']) ? ' retired ' . gmdate('Y-m-d H:i', (int) $k['retired_at']) : ''));
        }

        return ExitCode::OK;
    }

    private function authsign(): AuthSign
    {
        return Yii::$app->get('authsign');
    }
}
