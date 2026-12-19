<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
if (!getenv('RMS_DB_NAME')) { fwrite(STDERR, "Set RMS_DB_NAME to the intended schema.\n"); exit(1); }
require_once __DIR__ . '/../website/db.php';

$schema = [
    'tables' => []
];

// 1. Get all tables
$tables_result = mysqli_query($conn, "SHOW TABLES");
while ($table_row = mysqli_fetch_array($tables_result)) {
    $table_name = $table_row[0];
    $schema['tables'][$table_name] = [
        'columns' => [],
        'primary_key' => null,
        'create_statement' => ''
    ];

    // 2. Get columns for this table
    $columns_result = mysqli_query($conn, "SHOW COLUMNS FROM `$table_name`");
    while ($col = mysqli_fetch_assoc($columns_result)) {
        // Construct the column definition for ALTER TABLE
        $def = $col['Type'];
        if ($col['Null'] === 'NO') {
            $def .= " NOT NULL";
        } else {
            $def .= " DEFAULT NULL";
        }
        
        if ($col['Default'] !== null) {
             if (strtoupper($col['Default']) === 'CURRENT_TIMESTAMP') {
                 $def .= " DEFAULT CURRENT_TIMESTAMP";
             } else {
                 $def .= " DEFAULT '" . mysqli_real_escape_string($conn, $col['Default']) . "'";
             }
        }
        
        if ($col['Extra']) {
            $def .= " " . strtoupper($col['Extra']);
        }

        $schema['tables'][$table_name]['columns'][$col['Field']] = $def;

        if ($col['Key'] === 'PRI') {
            $schema['tables'][$table_name]['primary_key'] = $col['Field'];
        }
    }

    // 3. Get exact CREATE TABLE statement for complete table generation
    $create_result = mysqli_query($conn, "SHOW CREATE TABLE `$table_name`");
    $create_row = mysqli_fetch_array($create_result);
    $schema['tables'][$table_name]['create_statement'] = $create_row[1];
}

echo json_encode($schema, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
