<?php
require_once __DIR__ . '/database_connection.php';

function workspace_image_scope(): string {
    return substr(hash('sha256', TenantConnectionManager::workspaceSlug()), 0, 32);
}
function workspace_image_directory(): string {
    return dirname(__DIR__, 2) . '/uploads/profiles/' . workspace_image_scope();
}
function workspace_save_image(string $bytes, string $filename): void {
    if ($bytes === '' || strlen($bytes) > 5*1024*1024) throw new InvalidArgumentException('Image must be at most 5 MB.');
    $info = @getimagesizefromstring($bytes);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG,IMAGETYPE_PNG,IMAGETYPE_WEBP,IMAGETYPE_GIF], true) ||
        min($info[0],$info[1]) < 1 || max($info[0],$info[1]) > 4096 || $info[0]*$info[1] > 4194304) {
        throw new InvalidArgumentException('Upload a supported image of at most four megapixels.');
    }
    if (!function_exists('imagecreatefromstring')) throw new RuntimeException('Server image processing is unavailable.');
    $image = @imagecreatefromstring($bytes);
    if (!$image) throw new InvalidArgumentException('The image could not be decoded.');
    $dir = workspace_image_directory();
    if (!is_dir($dir) && !mkdir($dir,0750,true) && !is_dir($dir)) throw new RuntimeException('Image storage unavailable.');
    $temp = tempnam($dir, 'img-');
    if (!$temp) throw new RuntimeException('Image storage unavailable.');
    try {
        imagesavealpha($image, true);
        if (!imagepng($image,$temp) || !filesize($temp) || !rename($temp,$dir.'/'.$filename)) {
            throw new RuntimeException('Could not save image.');
        }
    } finally {
        imagedestroy($image);
        if (is_file($temp)) unlink($temp);
    }
}
