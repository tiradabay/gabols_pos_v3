<?php
declare(strict_types=1);
require_once __DIR__ . '/TaxService.php';

final class StoreInformationService
{
    private string $file;
    // Trusted dependency for isolated receipt tests; never selected by an HTTP field.
    private static ?self $receiptSource = null;

    /** Current merchant presentation only. Transaction/tax snapshots are never read or changed here. */
    public static function receiptInformation(): array
    {
        try {
            $values = (self::$receiptSource ??= new self())->read();
        } catch (Throwable $e) {
            // A settings read failure must not make an already-paid receipt unavailable.
            error_log('Receipt store information unavailable; using application defaults.');
            $values = self::defaults();
        }
        return array_intersect_key($values, array_flip([
            'store_name', 'address', 'contact_number', 'email', 'receipt_header', 'receipt_footer',
        ]));
    }

    public function __construct(?string $file = null)
    {
        // The controller never accepts this dependency from an HTTP field.
        $this->file = $file ?? APP_ROOT . '/storage/settings/store-information.json';
    }

    public static function defaults(): array
    {
        return ['store_name' => preg_replace('/ POS$/', '', APP_NAME), 'address' => '', 'contact_number' => '',
            'tax_rate' => TaxService::DEFAULT_RATE, 'email' => '', 'receipt_header' => "GABOL'S COFFEE & MORE", 'receipt_footer' => 'Good coffee. Better company.'];
    }

    public function load(int $actorId): array
    {
        UserAccess::requirePermission($actorId, 'settings');
        return $this->read();
    }

    /** Read-only access for POS operators; writing still requires an active Admin. */
    public function taxRate(): string
    {
        return $this->read()['tax_rate'];
    }

    /** Shared destination for account recovery; this is the editable Store Information email. */
    public function recoveryEmail(): string
    {
        return $this->read()['email'];
    }

    private function read(): array
    {
        if (!is_file($this->file)) { return self::defaults(); }
        $raw = file_get_contents($this->file);
        if ($raw === false) { throw new RuntimeException('Unable to read store information.'); }
        $values = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($values)) { throw new RuntimeException('Invalid saved store information.'); }
        return self::validate($values);
    }

    private static function validate(array $input): array
    {
        $limits = ['store_name' => 150, 'address' => 1000, 'contact_number' => 50, 'email' => 254, 'receipt_header' => 500, 'receipt_footer' => 500];
        $out = [];
        foreach ($limits as $key => $limit) {
            $value = $input[$key] ?? '';
            if (!is_string($value)) { throw new InvalidArgumentException('A store information value is invalid.'); }
            $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
            if (mb_strlen($value) > $limit || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
                throw new InvalidArgumentException(ucwords(str_replace('_', ' ', $key)) . ' is invalid or too long.');
            }
            if (in_array($key, ['store_name','contact_number','email'], true) && str_contains($value, "\n")) {
                throw new InvalidArgumentException('Store name, contact number and email must use a single line.');
            }
            $out[$key] = $value;
        }
        if ($out['store_name'] === '') { throw new InvalidArgumentException('Store Name is required.'); }
        if ($out['email'] !== '' && filter_var($out['email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Enter a valid email address or leave Email blank.');
        }
        $out['tax_rate'] = TaxService::normalizeRate(array_key_exists('tax_rate', $input) ? $input['tax_rate'] : TaxService::DEFAULT_RATE);
        return $out;
    }

    public function save(int $actorId, array $input): array
    {
        UserAccess::requirePermission($actorId, 'settings');
        if (!array_key_exists('tax_rate', $input)) { throw new InvalidArgumentException('Tax Rate is required.'); }
        $values = self::validate($input);
        $json = json_encode($values, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
        $directory = dirname($this->file);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Store information directory is unavailable.');
        }
        $lock = @fopen($this->file . '.lock', 'c+b');
        if (!$lock) { throw new RuntimeException('Unable to lock store information.'); }
        $temporary = null;
        try {
            if (!flock($lock, LOCK_EX)) { throw new RuntimeException('Unable to lock store information.'); }
            if (is_file($this->file)) {
                $history = $directory . '/history';
                if (!is_dir($history) && !@mkdir($history, 0700) && !is_dir($history)) { throw new RuntimeException('Unable to back up store information.'); }
                $backup = $history . '/store-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.json';
                if (!@copy($this->file, $backup)) { throw new RuntimeException('Unable to back up store information.'); }
            }
            $temporary = @tempnam($directory, '.store-');
            if ($temporary === false || file_put_contents($temporary, $json, LOCK_EX) !== strlen($json)
                || !@rename($temporary, $this->file)) {
                throw new RuntimeException('Store information could not be saved.');
            }
            $temporary = null;
            return $values;
        } finally {
            if (is_string($temporary) && is_file($temporary)) { unlink($temporary); }
            flock($lock, LOCK_UN); fclose($lock);
        }
    }
}
