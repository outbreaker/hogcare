<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-lib.php';

final class HogcareBrandingException extends RuntimeException {
    public function __construct(string $message, public readonly int $status) { parent::__construct($message); }
}

/** Nur Admin (branding.manage) darf Branding sehen/aendern (#15):
 * fremder Verein 404, Mitglied ohne Admin-Rolle (Labor, Paeppler,
 * Stationsleitung) 403. Keine Finder-/Personendaten im DTO. */
function hogcare_branding_actor(PDO $db, int $userId, int $tenantId): array {
    $stmt = $db->prepare('SELECT id FROM tenant_memberships WHERE tenant_id = ? AND user_id = ?
        AND is_active = 1 AND offboarded_at IS NULL AND offboard_label IS NULL');
    $stmt->execute([$tenantId, $userId]);
    $id = $stmt->fetchColumn();
    if ($id === false) { throw new HogcareBrandingException('Verein nicht gefunden.', 404); }
    $roles = hogcare_membership_roles($db, (int)$id);
    $can = false;
    foreach ($roles as $role) { $can = $can || hogcare_role_can($role, 'branding.manage'); }
    if (!$can) { throw new HogcareBrandingException('Dafür fehlt die Berechtigung.', 403); }
    return ['userId' => $userId, 'tenantId' => $tenantId, 'membershipId' => (int)$id, 'roles' => $roles];
}

function hogcare_branding_get(PDO $db, array $actor): array {
    $stmt = $db->prepare('SELECT name FROM tenants WHERE id = ?');
    $stmt->execute([$actor['tenantId']]);
    $name = $stmt->fetchColumn();
    if ($name === false) { throw new HogcareBrandingException('Verein nicht gefunden.', 404); }
    // Ohne Zeile branding null (statische branding.json bleibt wirksam);
    // clubName getrennt, damit das Formular ehrlich vorbefuellen kann.
    return ['branding' => hogcare_tenant_branding($db, (int)$actor['tenantId'], (string)$name),
        'clubName' => (string)$name];
}

function hogcare_branding_text(mixed $value, string $label, int $max, bool $required = true): string {
    if (!is_string($value)) {
        throw new HogcareBrandingException($label . ' ist ungültig.', 422);
    }
    $clean = trim(preg_replace('/[\x00-\x1f\x7f]/u', ' ', $value) ?? '');
    if ($required && $clean === '') {
        throw new HogcareBrandingException($label . ' darf nicht leer sein.', 422);
    }
    if (mb_strlen($clean) > $max) {
        throw new HogcareBrandingException($label . ' ist zu lang (höchstens ' . $max . ' Zeichen).', 422);
    }
    return $clean;
}

/** Kontrast-Gate wie src/branding.ts (WCAG): Palette nur als Ganzes,
 * wenn alle Textpaare lesbar bleiben, sonst 422 statt unlesbar. */
function hogcare_branding_readable(array $colors): bool {
    $lum = static function (string $hex): float {
        $channel = static function (int $i) use ($hex): float {
            $v = hexdec(substr($hex, $i, 2)) / 255;
            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        };
        return 0.2126 * $channel(1) + 0.7152 * $channel(3) + 0.0722 * $channel(5);
    };
    $contrast = static function (string $a, string $b) use ($lum): float {
        [$hi, $lo] = [max($lum($a), $lum($b)), min($lum($a), $lum($b))];
        return ($hi + 0.05) / ($lo + 0.05);
    };
    $mix = static function (string $a, string $b, float $w): string {
        $out = '#';
        foreach ([1, 3, 5] as $i) {
            $out .= str_pad(dechex((int)round(hexdec(substr($a, $i, 2)) * $w
                + hexdec(substr($b, $i, 2)) * (1 - $w))), 2, '0', STR_PAD_LEFT);
        }
        return $out;
    };
    $pairs = [
        ['#ffffff', $colors['primary'], 4.5], ['#ffffff', $colors['dark'], 4.5],
        [$mix('#ffffff', $colors['dark'], 0.85), $colors['dark'], 4.5],
        ['#ffffff', $mix('#ffffff', $colors['dark'], 0.12), 4.5],
        [$colors['dark'], $colors['background'], 4.5],
        [$colors['primary'], $colors['background'], 4.5],
        [$colors['dark'], $colors['accent'], 4.5],
        [$colors['dark'], $colors['border'], 4.5],
        [$mix($colors['accent'], '#ffffff', 0.25), $colors['primary'], 4.5],
        [$colors['dark'], $mix($colors['border'], '#ffffff', 0.35), 4.5],
        [$mix($colors['accent'], '#000000', 0.68), $colors['background'], 3.0],
        [$mix($colors['accent'], '#000000', 0.68), '#ffffff', 3.0],
    ];
    foreach ($pairs as [$a, $b, $min]) {
        if ($contrast($a, $b) < $min) { return false; }
    }
    return true;
}

/** Validierung deutsch, exakt die vorhandenen Branding-Werte (#37):
 * Vereinsname, Produktname, Titel, Untertitel, Logo-Pfad (kein Upload)
 * und fuenf Theme-Farben. Produktname/Titel bleiben HogCare. */
function hogcare_branding_validate(array $data): array {
    // Laenge wie tenants.name (VARCHAR(160), Migration 001).
    $clubName = hogcare_branding_text($data['clubName'] ?? null, 'Vereinsname', 160);
    $productName = hogcare_branding_text($data['productName'] ?? null, 'Produktname', 40);
    $title = hogcare_branding_text($data['title'] ?? null, 'Titel', 120);
    $tagline = hogcare_branding_text($data['tagline'] ?? null, 'Untertitel', 200, false);
    $logo = hogcare_branding_text($data['logo'] ?? null, 'Logo-Pfad', 120);
    if (!preg_match('/hogcare/i', $productName)) {
        throw new HogcareBrandingException('Der Produktname muss „HogCare“ enthalten.', 422);
    }
    if (!preg_match('/hogcare/i', $title)) {
        throw new HogcareBrandingException('Der Titel muss „HogCare“ enthalten.', 422);
    }
    if (!preg_match('#^branding/[A-Za-z0-9][A-Za-z0-9._-]*\.(svg|png|jpg|jpeg|webp)$#i', $logo)) {
        throw new HogcareBrandingException(
            'Der Logo-Pfad muss eine Datei im Branding-Ordner sein (z. B. branding/logo.svg).', 422);
    }
    $rawColors = is_array($data['colors'] ?? null) ? $data['colors'] : [];
    $labels = ['primary' => 'Primärfarbe', 'dark' => 'Dunkle Farbe', 'accent' => 'Akzentfarbe',
        'border' => 'Rahmenfarbe', 'background' => 'Hintergrundfarbe'];
    $colors = [];
    foreach ($labels as $key => $label) {
        $value = $rawColors[$key] ?? null;
        if (!is_string($value) || !preg_match('/^#[0-9a-f]{6}$/i', trim($value))) {
            throw new HogcareBrandingException($label . ' muss ein Hex-Wert wie #364a36 sein.', 422);
        }
        $colors[$key] = strtolower(trim($value));
    }
    if (!hogcare_branding_readable($colors)) {
        throw new HogcareBrandingException(
            'Die Farben ergeben zu wenig Kontrast für lesbaren Text. Bitte Palette anpassen.', 422);
    }
    return ['clubName' => $clubName, 'productName' => $productName, 'title' => $title,
        'tagline' => $tagline, 'logo' => $logo, 'colors' => $colors];
}

function hogcare_branding_update(PDO $db, array $actor, array $data): array {
    $values = hogcare_branding_validate($data);
    $tenantId = (int)$actor['tenantId'];
    $db->beginTransaction();
    try {
        // Rechte unter Sperren frisch pruefen, nicht aus dem Snapshot.
        $fresh = hogcare_write_actor($db, $tenantId, (int)$actor['membershipId'], (int)$actor['userId']);
        $can = false;
        foreach (($fresh['roles'] ?? []) as $role) {
            $can = $can || hogcare_role_can($role, 'branding.manage');
        }
        if ($fresh === null || !$can) {
            throw new HogcareBrandingException('Dafür fehlt die Berechtigung.', 403);
        }
        $stmt = $db->prepare('SELECT name FROM tenants WHERE id = ?');
        $stmt->execute([$tenantId]);
        $tenantName = $stmt->fetchColumn();
        if ($tenantName === false) {
            throw new HogcareBrandingException('Verein nicht gefunden.', 404);
        }
        $previous = hogcare_tenant_branding($db, $tenantId, (string)$tenantName);
        // Audit nur bei echter Aenderung: unveraendertes Speichern
        // schreibt nichts und erzeugt keinen Audit-Eintrag. Die erste
        // Zeile ist immer eine Aenderung (Tenant-Branding statt statisch).
        $changed = [];
        if ($previous === null) {
            if ($values['clubName'] !== (string)$tenantName) { $changed[] = 'clubname'; }
            foreach (['productName', 'title', 'tagline', 'logo'] as $field) {
                $changed[] = strtolower($field);
            }
            foreach (['primary', 'dark', 'accent', 'border', 'background'] as $key) {
                $changed[] = 'color_' . $key;
            }
        } else {
            foreach (['clubName', 'productName', 'title', 'tagline', 'logo'] as $field) {
                if ($previous[$field] !== $values[$field]) { $changed[] = strtolower($field); }
            }
            foreach (['primary', 'dark', 'accent', 'border', 'background'] as $key) {
                if ($previous['colors'][$key] !== $values['colors'][$key]) {
                    $changed[] = 'color_' . $key;
                }
            }
            if ($changed === []) {
                $db->commit();
                return ['branding' => $values, 'changed' => false];
            }
        }
        $db->prepare('UPDATE tenants SET name = ? WHERE id = ?')
            ->execute([$values['clubName'], $tenantId]);
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'mysql'
            ? 'INSERT INTO tenant_branding (tenant_id, product_name, title, tagline, logo,
                 color_primary, color_dark, color_accent, color_border, color_background,
                 updated_by_membership_id)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
               ON DUPLICATE KEY UPDATE product_name = VALUES(product_name), title = VALUES(title),
                 tagline = VALUES(tagline), logo = VALUES(logo),
                 color_primary = VALUES(color_primary), color_dark = VALUES(color_dark),
                 color_accent = VALUES(color_accent), color_border = VALUES(color_border),
                 color_background = VALUES(color_background),
                 updated_by_membership_id = VALUES(updated_by_membership_id)'
            : 'INSERT INTO tenant_branding (tenant_id, product_name, title, tagline, logo,
                 color_primary, color_dark, color_accent, color_border, color_background,
                 updated_by_membership_id)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
               ON CONFLICT(tenant_id) DO UPDATE SET product_name = excluded.product_name,
                 title = excluded.title, tagline = excluded.tagline, logo = excluded.logo,
                 color_primary = excluded.color_primary, color_dark = excluded.color_dark,
                 color_accent = excluded.color_accent, color_border = excluded.color_border,
                 color_background = excluded.color_background,
                 updated_by_membership_id = excluded.updated_by_membership_id';
        $db->prepare($sql)->execute([$tenantId, $values['productName'], $values['title'],
            $values['tagline'], $values['logo'], $values['colors']['primary'],
            $values['colors']['dark'], $values['colors']['accent'], $values['colors']['border'],
            $values['colors']['background'], (int)$actor['membershipId']]);
        // Audit nur Feldnamen (Codes), keine Werte/PII.
        hogcare_audit_log($db, $tenantId, (int)$actor['userId'], 'branding.updated',
            'tenant', $tenantId, ['changed_fields' => $changed]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
    return ['branding' => $values, 'changed' => true];
}
