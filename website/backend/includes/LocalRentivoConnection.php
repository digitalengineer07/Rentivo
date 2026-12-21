<?php
// Each database account has access only to filtered, updatable views.
final class LocalRentivoConnection extends mysqli {
    public function __construct($host, $user, $password, $database, $port, $slot) {
        parent::__construct($host, $user, $password, $database, $port);
        $context = getenv('RMS_DB_CONTEXT');
        if (!preg_match('/^[a-f0-9]{64}$/D', (string)$context)) {
            throw new RuntimeException('Missing workspace context.');
        }
        $bind = $this->prepare('SET @rentivo_context = ?');
        $bind->bind_param('s', $context);
        $bind->execute();
        $bind->close();
        $tenant = $this->query('SELECT tenant_id FROM active_workspace')->fetch_row();
        if (!$tenant || (string)$tenant[0] !== (string)$slot) {
            throw new RuntimeException('Unexpected workspace permissions.');
        }
    }
}
