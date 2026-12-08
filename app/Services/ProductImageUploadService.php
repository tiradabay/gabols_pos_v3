<?php

declare(strict_types=1);

class ProductImageUploadService
{
    public static function store(array $file): ?string
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if (!is_int($error)) {
            throw new InvalidArgumentException('The product image upload is invalid.');
        }
        if ($error === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($error !== UPLOAD_ERR_OK || !isset($file['tmp_name'], $file['size'])) {
            throw new InvalidArgumentException('The product image could not be uploaded.');
        }
        if ((!is_int($file['size']) && !is_string($file['size']))
            || !preg_match('/^\d+$/D', (string) $file['size'])
        ) {
            throw new InvalidArgumentException('The product image size is invalid.');
        }
        $size = (int) $file['size'];
        if ($size < 1 || $size > 5 * 1024 * 1024) {
            throw new InvalidArgumentException('Product images must be no larger than 5 MB.');
        }
        if (!is_string($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            throw new InvalidArgumentException('The uploaded image could not be verified.');
        }

        $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $extensions = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        if (!is_string($mimeType) || !isset($extensions[$mimeType])) {
            throw new InvalidArgumentException('Upload a JPG, PNG, or WebP product image.');
        }

        $image = getimagesize($file['tmp_name']);
        if ($image === false || $image['mime'] !== $mimeType
            || $image[0] < 1 || $image[1] < 1
            || $image[0] > 6000 || $image[1] > 6000
        ) {
            throw new InvalidArgumentException('The selected file is not a supported image or exceeds the image dimensions limit.');
        }

        $directory = APP_ROOT . '/public/uploads/products';
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the product image directory.');
        }

        $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mimeType];
        if (!move_uploaded_file($file['tmp_name'], $directory . '/' . $filename)) {
            throw new RuntimeException('Unable to store the uploaded product image.');
        }

        return 'uploads/products/' . $filename;
    }

    public static function removeNewImage(?string $relativePath): void
    {
        if ($relativePath === null || !preg_match('/^uploads\/products\/[a-f0-9]{32}\.(?:jpg|png|webp)$/D', $relativePath)) {
            return;
        }

        $path = APP_ROOT . '/public/' . $relativePath;
        if (is_file($path) && !unlink($path)) {
            error_log('Unable to remove a product image after its database update failed.');
        }
    }
}
