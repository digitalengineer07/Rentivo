<?php
function csv_literal($value): string {
    $value = (string)$value;
    return strspn($value, "=+-@\t\r", 0, 1) ? "'" . $value : $value;
}
