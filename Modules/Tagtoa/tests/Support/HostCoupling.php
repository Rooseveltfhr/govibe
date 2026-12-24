<?php

namespace Modules\Tagtoa\Tests\Support;

/**
 * Scanner des dépendances de TAGTOA envers son application hôte (Biztap). Utilisé par HostSeamTest :
 *  - clés STRICTES : aucune occurrence tolérée hors de la porte (Support\Host) ;
 *  - clés au CLIQUET : le nombre d'occurrences connues est figé dans tests/fixtures/host-coupling.json — il peut BAISSER (on met le
 *    fichier à jour), jamais monter : toute nouvelle dépendance à l'hôte fait échouer le test. C'est la feuille de route de S-1/S-2.
 */
class HostCoupling
{
    /** Clés où AUCUNE occurrence n'est tolérée en dehors de la porte. */
    public const STRICT = ['vcard', 'host-login-helper'];

    /** @var array<string,string> clé => expression régulière */
    public const PATTERNS = [
        'vcard'             => '/App\\\\{1,2}Models\\\\{1,2}Vcard/',
        'host-login-helper' => '/\bgetLogIn(TenantId|User)\s*\(/',
        'role-check'        => '/->hasRole\s*\(|@role\s*\(|@hasrole\b/i',
        'host-model'        => '/App\\\\{1,2}Models\\\\{1,2}(Role|User)\b/',
        'host-middleware'   => '/[\'"](valid\.user|multi_tenant|role:[^\'"]*)[\'"]/',
        'host-settings'     => '/\bgetSuperAdminSettingValue\s*\(/',
        'host-currency'     => '/\bcurrency_(original|rate_missing|rate|code|mismatch)\s*\(/',
        'host-controller'   => '/use App\\\\Http\\\\Controllers\\\\Controller;/',
        'raw-users-table'   => '/DB::table\(\s*[\'"]users[\'"]\s*\)|Schema::hasTable\(\s*[\'"]users[\'"]\s*\)/',
        'host-auth-routes'  => '/route\(\s*[\'"](login|register|logout|password\.request|home)[\'"]/',
        'host-layout'       => '/@include\(\s*[\'"]layouts\.menu[\'"]\s*\)/',
    ];

    /** Fichiers qui ont le droit de toucher l'hôte : la porte et son modèle de repli. */
    public const DOOR = ['app/Support/Host.php', 'app/Models/Host/HostVcard.php'];

    /**
     * @param  string[]  $dirs  sous-dossiers de $root à parcourir
     * @return array<string,array<string,int>>  clé => [fichier relatif => occurrences]
     */
    public static function scan(string $root, array $dirs = ['app', 'resources', 'routes'], array $door = self::DOOR): array
    {
        $out = [];
        foreach ($dirs as $d) {
            if (! is_dir($root.'/'.$d)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$d, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $rel = str_replace($root.'/', '', $f->getPathname());
                if (! in_array($f->getExtension(), ['php', 'js'], true) && ! str_ends_with($rel, '.blade.php')) {
                    continue;
                }
                if (str_contains($rel, 'resources/assets/') || in_array($rel, $door, true)) {
                    continue;
                }
                $src = file_get_contents($f->getPathname());
                foreach (self::PATTERNS as $cle => $re) {
                    $n = preg_match_all($re, $src);
                    if ($n) {
                        $out[$cle][$rel] = $n;
                    }
                }
            }
        }
        foreach ($out as &$fichiers) {
            ksort($fichiers);
        }
        ksort($out);

        return $out;
    }
}
