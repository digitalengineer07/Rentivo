<?php

function workspace_landlord_id(string $input): string {
    $id = strtoupper(trim($input));
    $short = preg_match('/^[2-9A-HJ-NP-Z]{6}$/D', $id)
        && preg_match('/[A-Z]/', $id) && preg_match('/[2-9]/', $id);
    if (!$short && !preg_match('/^[0-9]{6}$/D', $id) && !preg_match('/^LL-[2-9A-HJ-NP-Z]{10}$/D', $id)) {
        throw new InvalidArgumentException('Enter a valid Landlord ID.');
    }
    return $id;
}

function workspace_generate_landlord_id(): string {
    $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    do {
        $id = '';
        for ($index = 0; $index < 6; $index++) {
            $id .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
    } while (!preg_match('/[A-Z]/', $id) || !preg_match('/[2-9]/', $id));
    return $id;
}

function workspace_lookup(string $id): ?array {
    $id = workspace_landlord_id($id);
    $directory = workspace_directory_file('RMS_DIRECTORY_FILE');
    $entry = $directory[$id] ?? null;
    if ($entry === null && getenv('RMS_DIRECTORY_REGISTRY_FILE')) {
        $stmt = workspace_registry()->prepare('SELECT workspace FROM landlord_directory WHERE id = ?');
        $stmt->execute([$id]);
        $workspace = $stmt->fetchColumn();
        if ($workspace !== false) $entry = workspace_signup_entry($workspace);
    }
    return $entry === null ? null : ['id'=>$id, 'url'=>workspace_directory_entry_url($entry)];
}

function workspace_directory_file(string $setting): array {
    $file = getenv($setting);
    if (!$file) return [];
    $file = workspace_private_file($file);
    if (!is_readable($file)) throw new RuntimeException('Workspace directory unavailable.');
    $directory = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($directory)) throw new RuntimeException('Invalid workspace directory.');
    return $directory;
}

function workspace_private_file(string $file): string {
    $path = realpath($file);
    if (!$path || !is_file($path)) throw new RuntimeException('Workspace directory file unavailable.');
    $canonical = static function (string $value): string {
        $value = str_replace('\\', '/', $value);
        return DIRECTORY_SEPARATOR === '\\' ? strtolower($value) : $value;
    };
    foreach ([dirname(__DIR__, 2), $_SERVER['DOCUMENT_ROOT'] ?? ''] as $directory) {
        $root = $directory === '' ? false : realpath($directory);
        if ($root && str_starts_with($canonical($path), rtrim($canonical($root), '/') . '/')) {
            throw new RuntimeException('Workspace directory files must be outside the web root.');
        }
    }
    return $path;
}

function workspace_directory_entry_url(array $entry): string {
    return workspace_directory_base_url(is_string($entry['url'] ?? null) ? $entry['url'] : '');
}

function workspace_directory_base_url(string $url): string {
    $url = rtrim($url, '/');
    $scheme = getenv('RMS_DIRECTORY_ALLOW_HTTP') === '1' && getenv('RMS_ENV') !== 'production' ? 'https?' : 'https';
    // Canonical base URL. No credentials, query, fragments, or relative path segments.
    if (!preg_match("~^$scheme://[A-Za-z0-9.-]+(?::[0-9]{1,5})?(?:/[A-Za-z0-9_-]+)*$~D", $url)) {
        throw new RuntimeException('Invalid workspace URL.');
    }
    return $url;
}

function workspace_registry(): PDO {
    $file = getenv('RMS_DIRECTORY_REGISTRY_FILE');
    if (!$file || !is_file($file)) throw new RuntimeException('Workspace registration is unavailable.');
    $file = workspace_private_file($file);
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT=>4]);
    $db->exec('CREATE TABLE IF NOT EXISTS landlord_directory (workspace TEXT PRIMARY KEY, id TEXT NOT NULL UNIQUE)');
    $db->exec('CREATE TABLE IF NOT EXISTS activation_codes (
        code_hash TEXT PRIMARY KEY, workspace TEXT NOT NULL, expires_at INTEGER NOT NULL, redeemed_at INTEGER
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS login_attempts (
        ticket TEXT PRIMARY KEY, workspace TEXT NOT NULL, ip_key TEXT NOT NULL, account_key TEXT NOT NULL, attempted_at INTEGER NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS login_attempt_ip ON login_attempts(ip_key, attempted_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS login_attempt_account ON login_attempts(workspace, account_key, attempted_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS login_attempt_expiry ON login_attempts(attempted_at)');
    return $db;
}

function workspace_indexed_directory(): bool {
    if (defined('RENTIVO_HOSTED')) return true;
    return (PHP_SAPI === 'cli-server' || defined('RENTIVO_LOCAL_APACHE')) && getenv('RMS_ENV') === 'development'
        && getenv('RMS_LOCAL_INDEXED_DIRECTORY') === '1';
}

function workspace_signup_entry(string $workspace): ?array {
    if (!workspace_indexed_directory()) {
        return workspace_directory_file('RMS_DIRECTORY_SIGNUP_FILE')[$workspace] ?? null;
    }
    $stmt = workspace_registry()->prepare('SELECT * FROM workspace_routes WHERE workspace=?');
    $stmt->execute([$workspace]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function workspace_find_signup(string $activationCode): string {
    if (preg_match('/^[a-f0-9]{48}$/D', $activationCode)) {
        $hash = hash('sha256', $activationCode);
        if (workspace_indexed_directory()) {
            $stmt = workspace_registry()->prepare('SELECT * FROM workspace_routes WHERE activation_hash=?');
            $stmt->execute([$hash]);
            $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $entries = workspace_directory_file('RMS_DIRECTORY_SIGNUP_FILE');
        }
        foreach ($entries as $entry) {
            if (workspace_activation_current($entry['expires_at'] ?? null)
                && is_string($entry['activation_hash'] ?? null) && hash_equals($entry['activation_hash'], $hash)) {
                $check = workspace_registry()->prepare('SELECT redeemed_at FROM activation_codes WHERE code_hash = ?');
                $check->execute([$hash]);
                if ($check->fetchColumn()) break;
                return workspace_directory_entry_url($entry);
            }
        }
    }
    throw new InvalidArgumentException('The activation code is invalid or signup is unavailable.');
}

function workspace_activation_current($value): bool {
    return is_int($value) && $value > time();
}

function workspace_authorize_directory_call(string $workspace, string $publishKey): array {
    $entry = workspace_signup_entry($workspace);
    if (!preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D', $workspace) ||
        !preg_match('/^[a-f0-9]{64}$/D', $publishKey) ||
        !is_string($entry['publish_hash'] ?? null) ||
        !hash_equals($entry['publish_hash'], hash('sha256', $publishKey))) {
        throw new InvalidArgumentException('Workspace publication is unauthorized.');
    }
    workspace_directory_entry_url($entry);
    return $entry;
}

function workspace_registry_write(callable $operation) {
    $registry = workspace_registry();
    $registry->exec('BEGIN IMMEDIATE');
    try {
        $result = $operation($registry);
        $registry->exec('COMMIT');
        return $result;
    } catch (Throwable $failure) {
        $registry->exec('ROLLBACK');
        throw $failure;
    }
}

function workspace_reserve_activation(string $workspace, array $entry, string $hash): string {
    if (!workspace_activation_current($entry['expires_at'] ?? null) ||
        !preg_match('/^[a-f0-9]{64}$/D', $hash) ||
        !hash_equals((string)($entry['activation_hash'] ?? ''), $hash)) {
        throw new InvalidArgumentException('The activation code is invalid or expired.');
    }
    return workspace_registry_write(function (PDO $registry) use ($workspace, $entry, $hash) {
        $insert = $registry->prepare('INSERT OR IGNORE INTO activation_codes(code_hash,workspace,expires_at) VALUES (?,?,?)');
        $insert->execute([$hash, $workspace, $entry['expires_at']]);
        $find = $registry->prepare('SELECT workspace,expires_at,redeemed_at FROM activation_codes WHERE code_hash=?');
        $find->execute([$hash]);
        $row = $find->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['workspace'] !== $workspace || (int)$row['expires_at'] <= time() || $row['redeemed_at'] !== null) {
            throw new DomainException('The activation code is invalid, expired, or already used.');
        }
        return workspace_assign_directory_id($registry, $workspace);
    });
}

function workspace_confirm_activation(string $workspace, string $hash): void {
    $stmt = workspace_registry()->prepare('UPDATE activation_codes SET redeemed_at=COALESCE(redeemed_at,?)
        WHERE workspace=? AND code_hash=?');
    $stmt->execute([time(), $workspace, $hash]);
    if ($stmt->rowCount() !== 1) throw new InvalidArgumentException('No matching activation reservation.');
}

function workspace_assign_directory_id(PDO $registry, string $workspace): string {
    $find = $registry->prepare('SELECT id FROM landlord_directory WHERE workspace = ?');
    $insert = $registry->prepare('INSERT OR IGNORE INTO landlord_directory (workspace,id) VALUES (?,?)');
    $legacy = workspace_directory_file('RMS_DIRECTORY_FILE');
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $find->execute([$workspace]);
        $assigned = $find->fetchColumn();
        $find->closeCursor();
        if ($assigned !== false) return $assigned;
        $id = defined('RENTIVO_HOSTED') || (PHP_SAPI === 'cli-server' || defined('RENTIVO_LOCAL_APACHE')) && getenv('RMS_LOCAL_OUTBOX') && getenv('RMS_ENV') === 'development'
            ? (string)random_int(100000, 999999) : workspace_generate_landlord_id();
        if (!array_key_exists($id, $legacy)) {
            $insert->execute([$workspace, $id]);
            if ($insert->rowCount() === 1) return $id;
        }
    }
    throw new RuntimeException('Unable to assign a unique Landlord ID.');
}

function workspace_admit_login(string $workspace, string $ip, string $account): ?string {
    if (!preg_match('/^[a-f0-9]{64}$/D', $ip) || !preg_match('/^[a-f0-9]{64}$/D', $account)) {
        throw new InvalidArgumentException('Invalid login buckets.');
    }
    return workspace_registry_write(function (PDO $registry) use ($workspace, $ip, $account) {
        $now = time();
        $purge = $registry->prepare('DELETE FROM login_attempts WHERE attempted_at <= ?');
        $purge->execute([$now - 900]);
        $count = $registry->prepare('SELECT
            (SELECT COUNT(*) FROM login_attempts WHERE ip_key=?),
            (SELECT COUNT(*) FROM login_attempts WHERE workspace=? AND account_key=?)');
        $count->execute([$ip, $workspace, $account]);
        $limits = $count->fetch(PDO::FETCH_NUM);
        if ((int)$limits[0] >= 5 || (int)$limits[1] >= 5) return null;
        $ticket = bin2hex(random_bytes(24));
        $insert = $registry->prepare('INSERT INTO login_attempts VALUES (?,?,?,?,?)');
        $insert->execute([$ticket, $workspace, $ip, $account, $now]);
        return $ticket;
    });
}

function workspace_release_login(string $workspace, string $ticket): void {
    if (!preg_match('/^[a-f0-9]{48}$/D', $ticket)) throw new InvalidArgumentException('Invalid login ticket.');
    $delete = workspace_registry()->prepare('DELETE FROM login_attempts WHERE workspace=? AND ticket=?');
    $delete->execute([$workspace, $ticket]);
}
