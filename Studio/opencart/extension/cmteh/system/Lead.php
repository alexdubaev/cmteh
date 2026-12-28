<?php

declare(strict_types=1);

namespace Cmteh;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/LeadInput.php';
require_once __DIR__ . '/Catalog.php';
require_once __DIR__ . '/Inventory.php';

final class Lead
{
    private const SCHEMA_VERSION = 5;
    private const GLOBAL_LIMIT = 240;
    private const CLIENT_LIMIT = 12;

    public function __construct(private readonly PDO $pdo, private readonly string $prefix, private readonly int $storeId = 0, private readonly int $languageId = 1)
    {
        if (!preg_match('/^[a-zA-Z0-9_]{0,40}$/D', $prefix)) {
            throw new InvalidArgumentException('Invalid lead table prefix.');
        }
    }

    public function migrate(): void
    {
        $table = $this->prefix . 'cmteh_lead';
        $options = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS {$table}_schema (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            version INT UNSIGNED NOT NULL
        ) $options");
        $version = (int) $this->pdo->query("SELECT version FROM {$table}_schema WHERE id = 1")->fetchColumn();
        if ($version > self::SCHEMA_VERSION) {
            throw new RuntimeException('Unsupported lead schema version.');
        }
        if ($version === self::SCHEMA_VERSION) {
            return;
        }

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS {$table} (
            lead_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            public_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
            request_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
            fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            name VARCHAR(100) NOT NULL,
            phone VARCHAR(40),
            email VARCHAR(254),
            company VARCHAR(1000),
            message TEXT,
            page_url VARCHAR(1000),
            created_at DATETIME NOT NULL
        ) $options");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS {$table}_item (
            lead_id BIGINT UNSIGNED NOT NULL,
            position SMALLINT UNSIGNED NOT NULL,
            article VARCHAR(128) NOT NULL,
            quantity INT UNSIGNED NOT NULL,
            PRIMARY KEY (lead_id, position),
            FOREIGN KEY (lead_id) REFERENCES {$table} (lead_id)
        ) $options");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS {$table}_outbox (
            lead_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            status ENUM('pending','retry','sent','failed') NOT NULL DEFAULT 'pending',
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            available_at DATETIME NOT NULL,
            sent_at DATETIME,
            last_error VARCHAR(64) CHARACTER SET ascii,
            KEY due (status, available_at, lead_id),
            FOREIGN KEY (lead_id) REFERENCES {$table} (lead_id)
        ) $options");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS {$table}_rate (
            window_minute BIGINT UNSIGNED NOT NULL,
            scope_key BINARY(32) NOT NULL,
            hits SMALLINT UNSIGNED NOT NULL,
            PRIMARY KEY (window_minute, scope_key)
        ) $options");
        $columns = $this->pdo->query("SHOW COLUMNS FROM {$table}_item")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['product_id' => 'VARCHAR(160)', 'product_sku' => 'VARCHAR(128)',
            'product_brand' => 'VARCHAR(255)', 'product_title' => 'VARCHAR(255)'] as $column => $type) {
            if (!in_array($column, $columns, true)) {
                $this->pdo->exec("ALTER TABLE {$table}_item ADD COLUMN $column $type NULL");
            }
        }
        $identityColumn = $this->pdo->query("SHOW COLUMNS FROM {$table}_item LIKE 'product_id'")->fetch(PDO::FETCH_ASSOC);
        if (preg_match('/^varchar\((\d+)\)$/iD', $identityColumn['Type'], $length) && (int) $length[1] < 160) {
            $this->pdo->exec("ALTER TABLE {$table}_item MODIFY COLUMN product_id VARCHAR(160) NULL");
        }
        // Schema 4: consent to personal data processing (nullable for rows saved before it).
        $leadColumns = $this->pdo->query("SHOW COLUMNS FROM {$table}")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['consent_at' => 'DATETIME', 'policy_version' => 'VARCHAR(32)'] as $column => $type) {
            if (!in_array($column, $leadColumns, true)) {
                $this->pdo->exec("ALTER TABLE {$table} ADD COLUMN $column $type NULL");
            }
        }
        // Schema 5: optional delivery city and company INN (MK-12) and the client acknowledgement queue.
        foreach (['delivery_city' => 'VARCHAR(100)', 'company_inn' => 'VARCHAR(12)'] as $column => $type) {
            if (!in_array($column, $leadColumns, true)) {
                $this->pdo->exec("ALTER TABLE {$table} ADD COLUMN $column $type NULL");
            }
        }
        // No foreign key: test fixtures drop tables by prefix in arbitrary order; rows are written in the lead transaction.
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS {$table}_ack (
            lead_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
            status ENUM('pending','retry','sent','failed') NOT NULL DEFAULT 'pending',
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            available_at DATETIME NOT NULL,
            sent_at DATETIME,
            last_error VARCHAR(64) CHARACTER SET ascii,
            KEY due (status, available_at, lead_id)
        ) $options");
        $this->pdo->exec("INSERT INTO {$table}_schema (id, version) VALUES (1, 5)
            ON DUPLICATE KEY UPDATE version = 5");
    }

    /**
     * The router reads at most 512001 bytes and verifies request method and origin.
     *
     * @return array{status: int, body: array, headers?: array<string, string>}
     */
    public function submit(string $raw, string $clientAddress, array $headers = []): array
    {
        return $this->submitRequest($raw, $clientAddress, $headers, false);
    }

    private function submitRequest(string $raw, string $clientAddress, array $headers, bool $warehouse): array
    {
        if (strlen($raw) > 512000) {
            return self::error(413, 'Заявка слишком большая.');
        }
        $contentType = $headers['content-type'] ?? '';
        if (!is_string($contentType) || strtolower(trim(explode(';', $contentType, 2)[0])) !== 'application/json') {
            return self::error(415, 'Отправьте заявку в формате JSON.');
        }

        try {
            $now = time();
            if (!$this->allowAttempt($clientAddress, $now)) {
                return self::error(429, 'Слишком много запросов. Попробуйте чуть позже.')
                    + ['headers' => ['Retry-After' => (string) (60 - $now % 60)]];
            }
            [$key, $data] = $warehouse ? LeadInput::parseWarehouse($raw) : LeadInput::parse($raw);

            return $this->save($key, $data);
        } catch (InventoryException $error) {
            return self::error($error->status, $error->getMessage());
        } catch (ConsentRequired) {
            return Privacy::rejection();
        } catch (InvalidArgumentException $error) {
            return self::error(400, $error->getMessage());
        } catch (Throwable $error) {
            error_log('CMTEH lead failed (' . get_class($error) . ')');

            return self::error(503, 'Сохранение заявки не подтверждено. Повторите отправку.');
        }
    }

    /**
     * Client key for rate limits: X-Forwarded-For is read only when REMOTE_ADDR is a trusted proxy
     * (CSV of IPs or CIDR ranges, setting cmteh_trusted_proxies); the right-most untrusted valid address wins.
     */
    public static function clientAddress(string $remoteAddress, ?string $forwardedFor, string $trustedProxies): string
    {
        $trusted = array_values(array_filter(array_map('trim', explode(',', $trustedProxies)), 'strlen'));
        if ($forwardedFor === null || $trusted === [] || !self::trusted($remoteAddress, $trusted)) {
            return $remoteAddress;
        }
        foreach (array_reverse(array_map('trim', explode(',', $forwardedFor))) as $hop) {
            if (!filter_var($hop, FILTER_VALIDATE_IP)) {
                return $remoteAddress;
            }
            if (!self::trusted($hop, $trusted)) {
                return $hop;
            }
        }

        return $remoteAddress;
    }

    private static function trusted(string $address, array $trusted): bool
    {
        $packed = filter_var($address, FILTER_VALIDATE_IP) ? inet_pton($address) : false;
        if ($packed === false) {
            return false;
        }
        foreach ($trusted as $entry) {
            [$network, $bits] = array_pad(explode('/', $entry, 2), 2, null);
            $base = filter_var($network, FILTER_VALIDATE_IP) ? inet_pton($network) : false;
            if ($base === false || strlen($base) !== strlen($packed)) {
                continue;
            }
            $bits = $bits === null ? strlen($base) * 8 : (ctype_digit($bits) ? (int) $bits : -1);
            if ($bits < 0 || $bits > strlen($base) * 8) {
                continue;
            }
            $bytes = intdiv($bits, 8);
            $rest = $bits % 8;
            if (substr($packed, 0, $bytes) === substr($base, 0, $bytes)
                && ($rest === 0 || ((ord($packed[$bytes]) ^ ord($base[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0)) {
                return true;
            }
        }

        return false;
    }

    public function submitWarehouse(string $raw, string $clientAddress, array $headers = []): array
    {
        return $this->submitRequest($raw, $clientAddress, $headers, true);
    }

    public function list(int $page): array
    {
        $table = $this->prefix . 'cmteh_lead';
        $total = (int) $this->pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
        $pages = max(1, (int) ceil($total / 50));
        $page = max(1, min($page, $pages));
        $offset = ($page - 1) * 50;
        $rows = $this->pdo->query("SELECT l.public_id, l.name, l.company, l.created_at, o.status, o.attempts
            FROM {$table} l INNER JOIN {$table}_outbox o ON o.lead_id = l.lead_id
            ORDER BY l.lead_id DESC LIMIT 50 OFFSET $offset")->fetchAll(PDO::FETCH_ASSOC);

        return ['rows' => $rows, 'page' => $page, 'pages' => $pages, 'total' => $total];
    }

    public function find(string $publicId): ?array
    {
        $table = $this->prefix . 'cmteh_lead';
        $query = $this->pdo->prepare("SELECT l.lead_id, l.public_id, l.name, l.phone, l.email,
            l.company, l.delivery_city, l.company_inn, l.message, l.page_url, l.consent_at, l.policy_version, l.created_at, o.status, o.attempts, o.sent_at, o.available_at
            FROM {$table} l INNER JOIN {$table}_outbox o ON o.lead_id = l.lead_id
            WHERE l.public_id = ?");
        $query->execute([$publicId]);
        $lead = $query->fetch(PDO::FETCH_ASSOC);
        if (!$lead) {
            return null;
        }
        $inventory = $this->inventoryReady();
        $extra = $inventory ? ', w.offer_id, w.offer_version, w.warehouse_code, w.warehouse_name, w.warehouse_city, w.unit_price, w.currency, w.delivery_term, w.availability_status' : '';
        $join = $inventory ? " LEFT JOIN {$this->prefix}cmteh_lead_inventory w ON w.lead_id=i.lead_id AND w.position=i.position" : '';
        $items = $this->pdo->prepare("SELECT i.article, i.quantity, i.product_id, i.product_sku, i.product_brand, i.product_title$extra FROM {$table}_item i$join
            WHERE i.lead_id = ? ORDER BY i.position");
        $items->execute([$lead['lead_id']]);
        unset($lead['lead_id']);
        $lead['items'] = $items->fetchAll(PDO::FETCH_ASSOC);
        foreach ($lead['items'] as $index => $item) {
            if (($item['offer_id'] ?? null) === '') {
                $lead['items'][$index]['catalog_terms'] = $item['delivery_term'];
                $lead['items'][$index]['delivery_term'] = null;
            }
        }

        return $lead;
    }

    private function allowAttempt(string $address, int $now): bool
    {
        $table = $this->prefix . 'cmteh_lead_rate';
        $minute = intdiv($now, 60);
        $packed = filter_var($address, FILTER_VALIDATE_IP) ? inet_pton($address) : '';
        if (strlen($packed) === 16) {
            $packed = str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")
                ? substr($packed, 12)
                : substr($packed, 0, 8);
        }

        $this->pdo->beginTransaction();
        try {
            // The shared counter grows only for attempts within the client's own quota (EN-04).
            $allowed = $this->countAttempt($table, $minute, hash('sha256', 'ip:' . $packed, true), self::CLIENT_LIMIT) <= self::CLIENT_LIMIT;
            if ($allowed) {
                $global = $this->countAttempt($table, $minute, hash('sha256', 'all', true), self::GLOBAL_LIMIT);
                if ($global === 1) {
                    $prune = $this->pdo->prepare("DELETE FROM {$table} WHERE window_minute < ?
                        ORDER BY window_minute LIMIT 512");
                    $prune->execute([$minute - 1]);
                }
                $allowed = $global <= self::GLOBAL_LIMIT;
            }
            $this->pdo->commit();

            return $allowed;
        } catch (Throwable $error) {
            $this->rollback();
            throw $error;
        }
    }

    private function countAttempt(string $table, int $minute, string $scope, int $limit): int
    {
        $update = $this->pdo->prepare("INSERT INTO {$table} (window_minute, scope_key, hits) VALUES (?, ?, 1)
            ON DUPLICATE KEY UPDATE hits = LEAST(hits + 1, ?)");
        $update->execute([$minute, $scope, $limit + 1]);
        $count = $this->pdo->prepare("SELECT hits FROM {$table} WHERE window_minute = ? AND scope_key = ?");
        $count->execute([$minute, $scope]);

        return (int) $count->fetchColumn();
    }

    private function save(string $key, array $data): array
    {
        $table = $this->prefix . 'cmteh_lead';
        // Consent and display metadata can change on reload. Preserve the first successful snapshot on replay.
        $fingerprint = hash('sha256', json_encode(array_diff_key($data, ['policy_version' => true, 'shown_terms' => true]), JSON_THROW_ON_ERROR));
        $publicId = LeadInput::uuid();
        // Read product details after waiting for its mutex without locking the
        // brand rows a catalog writer may already hold while updating mappings.
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $this->pdo->beginTransaction();
        try {
            $insert = $this->pdo->prepare("INSERT INTO {$table}
                (public_id, request_key, fingerprint, name, phone, email, company, delivery_city, company_inn, message, page_url,
                consent_at, policy_version, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?, UTC_TIMESTAMP())
                ON DUPLICATE KEY UPDATE lead_id = lead_id");
            $insert->execute([$publicId, $key, $fingerprint, $data['name'], $data['phone'], $data['email'],
                $data['company'], $data['delivery_city'] ?? null, $data['company_inn'] ?? null, $data['message'],
                $data['page_url'], $data['policy_version']]);

            // The unique insert obtains the key lock. Read the winning row within that lock.
            $find = $this->pdo->prepare("SELECT lead_id, public_id, fingerprint FROM {$table}
                WHERE request_key = ? FOR UPDATE");
            $find->execute([$key]);
            $saved = $find->fetch(PDO::FETCH_ASSOC);
            if (!$saved) {
                throw new RuntimeException('Lead key was not persisted.');
            }
            if (!hash_equals($saved['fingerprint'], $fingerprint)) {
                $this->pdo->rollBack();

                return self::error(409, 'Этот идентификатор уже относится к другой заявке.');
            }

            $replayed = $saved['public_id'] !== $publicId;
            if (!$replayed) {
                $this->saveItems($table, (string) $saved['lead_id'], $data['items'], $data['shown_terms'] ?? []);
                $notify = $this->pdo->prepare("INSERT INTO {$table}_outbox (lead_id, available_at)
                    VALUES (?, UTC_TIMESTAMP())");
                $notify->execute([$saved['lead_id']]);
                if ($data['email'] !== null) {
                    $acknowledge = $this->pdo->prepare("INSERT INTO {$table}_ack (lead_id, available_at)
                        VALUES (?, UTC_TIMESTAMP())");
                    $acknowledge->execute([$saved['lead_id']]);
                }
            }
            $body = ['id' => $saved['public_id'], 'replayed' => $replayed];
            if (($replayed || !empty($data['shown_terms'])) && $this->inventoryReady()) {
                $changes = $this->pdo->prepare("SELECT 1 FROM {$table}_inventory
                    WHERE lead_id = ? AND offer_id = '' AND offer_version = 'catalog-changed' LIMIT 1");
                $changes->execute([$saved['lead_id']]);
                if ($changes->fetchColumn()) $body['terms_changed'] = true;
            }
            $this->pdo->commit();

            return ['status' => 200, 'body' => $body];
        } catch (Throwable $error) {
            $this->rollback();
            throw $error;
        }
    }

    private function saveItems(string $table, string $leadId, array $items, array $shown): void
    {
        $ids = array_column($items, 'product_id');
        $ready = $this->inventoryReady();
        if ($ready && $ids) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            // Acquire individual primary-key mutexes in native numeric order,
            // independent of the optimizer's chosen source-ID index scan.
            $map = $this->pdo->prepare("SELECT product_id FROM {$this->prefix}cmteh_product WHERE source_id IN ($marks)");
            $map->execute($ids);
            $nativeIds = array_map('intval', $map->fetchAll(PDO::FETCH_COLUMN));
            sort($nativeIds, SORT_NUMERIC);
            foreach ($nativeIds as $nativeId) {
                $lock = $this->pdo->prepare("SELECT product_id FROM {$this->prefix}product WHERE product_id=? FOR UPDATE");
                $lock->execute([$nativeId]); $lock->fetchAll();
                $lock = $this->pdo->prepare("SELECT product_id FROM {$this->prefix}cmteh_inventory_product WHERE product_id=? FOR UPDATE");
                $lock->execute([$nativeId]); $lock->fetchAll();
            }
            $managed = $this->pdo->prepare("SELECT x.source_id FROM {$this->prefix}cmteh_inventory_product ip
                JOIN {$this->prefix}cmteh_product x ON x.product_id=ip.product_id
                WHERE x.source_id IN ($marks) FOR UPDATE");
            $managed->execute($ids);
            $managedIds = $managed->fetchAll(PDO::FETCH_COLUMN);
            foreach ($items as $item) {
                if (isset($item['product_id']) && in_array($item['product_id'], $managedIds, true) && !isset($item['offer_id'])) {
                    throw new InventoryException('stale_offer', 'Для этого товара выберите склад в каталоге.', 409);
                }
            }
        }
        $snapshots = $ready ? (new Inventory($this->pdo, $this->prefix, $this->storeId, $this->languageId))->resolveSelectedOffers($items) : [];
        if (!$ready && array_filter($items, static fn(array $item): bool => isset($item['offer_id']))) {
            throw new InventoryException('stale_offer', 'Предложения складов временно недоступны.', 409);
        }
        $products = $ids ? (new Catalog($this->pdo, $this->prefix, $this->languageId, $this->storeId))->leadProductSnapshots($ids) : [];
        foreach ($items as $item) {
            if (!isset($item['product_id'])) continue;
            $product = $products[$item['product_id']] ?? null;
            if (!$product || CatalogInput::normalize($product['sku']) !== CatalogInput::normalize($item['article'])) {
                throw new InvalidArgumentException('Выбранный товар недоступен или артикул изменился. Проверьте корзину.');
            }
        }
        $insert = $this->pdo->prepare("INSERT INTO {$table}_item
            (lead_id, position, article, quantity, product_id, product_sku, product_brand, product_title)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($items as $position => $item) {
            $product = isset($item['product_id']) ? $products[$item['product_id']] : null;
            $insert->execute([$leadId, $position + 1, $item['article'], $item['quantity'],
                $product['id'] ?? null, $product['sku'] ?? null, $product['brand'] ?? null, $product['title'] ?? null]);
            if ($ready && isset($product['availability_status']) && !isset($item['offer_id'])) {
                $snapshots[$position] = self::catalogSnapshot($product, $shown[$position] ?? null);
            }
            if (isset($snapshots[$position])) {
                $snapshot = $snapshots[$position];
                $save = $this->pdo->prepare("INSERT INTO {$this->prefix}cmteh_lead_inventory
                    (lead_id,position,offer_id,offer_version,warehouse_code,warehouse_name,warehouse_city,unit_price,currency,delivery_term,availability_status)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?)");
                $save->execute([$leadId,$position+1,$snapshot['offer_id'],$snapshot['offer_version'],
                    $snapshot['warehouse_code'],$snapshot['warehouse_name'],$snapshot['warehouse_city'],
                    $snapshot['unit_price'],$snapshot['currency'],$snapshot['delivery_term'],$snapshot['availability_status']]);
            }
        }
    }

    /**
     * An empty offer ID distinguishes a non-binding catalogue line from a warehouse selection.
     * Use the existing terms column for the comparison, keeping price and stock server-authoritative.
     */
    private static function catalogSnapshot(array $product, ?array $shown): array
    {
        $native = (float) $product['price'];
        $fixed = $product['price_status'] === 'fixed' && $native >= 0 && $native <= 9999999999999.99
            && ($native > 0 || $product['confirm_zero_price']) && preg_match('/^[A-Z]{3}$/D', $product['currency'] ?? '');
        $price = $fixed ? number_format($native, 2, '.', '') : null;
        $currency = $fixed ? $product['currency'] : '';
        $stock = $product['availability_status'];
        $changed = $shown && ($shown['price'] !== $price || $shown['currency'] !== $currency || $shown['availability_status'] !== $stock);
        $describe = static function (?string $value, string $code, string $status): string {
            $availability = match ($status) {
                'in_stock' => 'в наличии', 'out_of_stock' => 'нет в наличии', default => 'под заказ',
            };
            return ($value === null ? 'цена по запросу' : "$value $code за шт.") . ', ' . $availability;
        };
        $terms = $changed ? 'Условия изменились. ' : '';
        if ($shown) {
            $terms .= 'В браузере (' . $shown['shown_at'] . '): '
                . $describe($shown['price'], $shown['currency'], $shown['availability_status']) . '. ';
        }
        $terms .= 'При получении заявки: ' . $describe($price, $currency, $stock) . '. Без резерва.';
        return [
            'offer_id' => '', 'offer_version' => $changed ? 'catalog-changed' : 'catalog',
            'warehouse_code' => '', 'warehouse_name' => '', 'warehouse_city' => '',
            'unit_price' => $price, 'currency' => $currency,
            'delivery_term' => $terms, 'availability_status' => $stock,
        ];
    }

    private function inventoryReady(): bool
    {
        $query = $this->pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
        $query->execute([$this->prefix . 'cmteh_lead_inventory']);
        return (int) $query->fetchColumn() === 1;
    }

    private function rollback(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private static function error(int $status, string $message): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }
}
