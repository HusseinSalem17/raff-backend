<?php

namespace App\Models;

use CodeIgniter\Database\BaseConnection;
use DomainException;

class TechMarketplace
{
    public const CATEGORIES = [
        'phones' => 'موبايلات',
        'laptops' => 'لابتوبات',
        'tablets' => 'تابلت',
        'accessories' => 'إكسسوارات',
        'components' => 'قطع ومكونات',
        'gaming' => 'ألعاب وأجهزة',
    ];

    public const PAGE_SIZE = 24;

    private const ACTIVE_HOLD = "(r.status IN ('under_review', 'confirmed')
        OR (r.status = 'awaiting_transfer' AND r.expires_at > UTC_TIMESTAMP()))";

    public function __construct(private BaseConnection $db)
    {
    }

    public function catalog(string $category, string $search, ?int $id = null, int $page = 1): array
    {
        $builder = $this->db->table('tech_products p')
            ->select('p.*, s.name AS store_name, s.city, s.address')
            ->select('p.stock - ' . $this->holdCountSql() . ' AS available', false)
            ->join('tech_stores s', 's.vendor_id = p.vendor_id')
            ->join('partner_details pd', 'pd.partner_id = p.vendor_id AND pd.is_approved = 1')
            ->join('users u', 'u.id = p.vendor_id AND u.active = 1')
            ->where('p.active', 1);

        if ($category !== '') {
            $builder->where('p.category', $category);
        }
        if ($search !== '') {
            $builder->groupStart()->like('p.name', $search)->orLike('s.name', $search)
                ->orLike('s.city', $search)->groupEnd();
        }
        if ($id !== null) {
            $builder->where('p.id', $id);
        }
        $builder->orderBy('p.id', 'DESC');
        if ($id !== null) {
            return $builder->get(1)->getResultArray();
        }
        return $builder->get(self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE)->getResultArray();
    }

    public function inventory(int $vendor): array
    {
        return $this->db->table('tech_products p')->select('p.*')
            ->select($this->holdCountSql() . ' AS held', false)
            ->where('p.vendor_id', $vendor)->orderBy('p.id', 'DESC')->get()->getResultArray();
    }

    public function store(int $vendor): ?array
    {
        return $this->db->table('tech_stores')->where('vendor_id', $vendor)->get()->getRowArray();
    }

    public function saveStore(int $vendor, array $fields): void
    {
        $this->db->table('tech_stores')->upsert(['vendor_id' => $vendor] + $fields);
    }

    public function saveProduct(int $vendor, int $id, array $fields): void
    {
        $this->transaction(function () use ($vendor, $id, $fields) {
            $this->lockStore($vendor);
            if ($id > 0) {
                $product = $this->lockProduct($id);
                if (!$product || (int) $product['vendor_id'] !== $vendor) {
                    throw new DomainException('المنتج غير موجود في مخزون محلك.');
                }
                if ($fields['stock'] < $this->held($id)) {
                    throw new DomainException('كمية المخزون أقل من عدد القطع المحجوزة.');
                }
            }
            $duplicate = $this->db->table('tech_products')->where('vendor_id', $vendor)
                ->where('sku', $fields['sku'])->where('id !=', $id)->countAllResults();
            if ($duplicate) {
                throw new DomainException('كود المنتج مستخدم بالفعل في محلك.');
            }
            $table = $this->db->table('tech_products');
            if ($id > 0) {
                $table->where(['id' => $id, 'vendor_id' => $vendor])->update($fields);
            } else {
                $table->insert(['vendor_id' => $vendor] + $fields);
            }
        });
    }

    public function reserve(int $id, string $name, string $phone): string
    {
        return $this->transaction(function () use ($id, $name, $phone) {
            $product = $this->lockProduct($id);
            if (!$product || !$this->catalog('', '', $id)) {
                throw new DomainException('المنتج غير متاح للحجز.');
            }
            $existing = $this->db->table('tech_reservations r')->where('r.product_id', $id)
                ->where('r.customer_phone', $phone)->where(self::ACTIVE_HOLD, null, false)
                ->countAllResults();
            if ($existing) {
                throw new DomainException('فيه حجز قائم للمنتج بنفس رقم الموبايل. افتح رابط الحجز الموجود معك.');
            }
            if ($product['stock'] <= $this->held($id)) {
                throw new DomainException('الكمية المتاحة اتحجزت. جرّب منتج تاني.');
            }
            $store = $this->store((int) $product['vendor_id']);
            $reference = bin2hex(random_bytes(16));
            $this->db->table('tech_reservations')
                ->set('expires_at', 'UTC_TIMESTAMP() + INTERVAL 60 MINUTE', false)
                ->insert([
                    'reference' => $reference,
                    'product_id' => $id,
                    'customer_name' => $name,
                    'customer_phone' => $phone,
                    'product_name' => $product['name'],
                    'price_egp' => $product['price_egp'],
                    'deposit_egp' => $product['deposit_egp'],
                    'transfer_instructions' => $store['transfer_instructions'],
                    'status' => 'awaiting_transfer',
                ]);
            return $reference;
        });
    }

    public function reservation(string $reference): ?array
    {
        return $this->reservationQuery()->where('r.reference', $reference)->get()->getRowArray();
    }

    public function vendorReservations(int $vendor): array
    {
        return $this->reservationQuery()->where('p.vendor_id', $vendor)
            ->orderBy('r.id', 'DESC')->get()->getResultArray();
    }

    public function submitTransfer(string $reference, string $transfer): void
    {
        $reservation = $this->reservation($reference);
        if (!$reservation) {
            throw new DomainException('الحجز غير موجود.');
        }
        $this->transaction(function () use ($reservation, $reference, $transfer) {
            $this->lockProduct((int) $reservation['product_id']);
            $this->db->table('tech_reservations')->where('reference', $reference)
                ->where('status', 'awaiting_transfer')->where('expires_at > UTC_TIMESTAMP()', null, false)
                ->update(['status' => 'under_review', 'transfer_reference' => $transfer]);
            if ($this->db->affectedRows() !== 1) {
                throw new DomainException('الحجز انتهى أو تم إرسال مرجع التحويل بالفعل.');
            }
        });
    }

    public function updateReservation(int $vendor, string $reference, string $action): void
    {
        $this->transaction(function () use ($vendor, $reference, $action) {
            $this->lockStore($vendor);
            $reservation = $this->reservation($reference);
            if (!$reservation || (int) $reservation['vendor_id'] !== $vendor) {
                throw new DomainException('الحجز غير موجود في محلك.');
            }
            $this->lockProduct((int) $reservation['product_id']);
            $reservation = $this->reservation($reference);
            $status = $reservation['status'];
            $next = match ([$status, $action]) {
                ['under_review', 'confirm'] => 'confirmed',
                ['under_review', 'reject'] => 'rejected',
                ['confirmed', 'collect'] => 'collected',
                default => throw new DomainException('الإجراء غير متاح في حالة الحجز الحالية.'),
            };

            if ($next === 'confirmed') {
                $used = $this->db->table('tech_reservations r')
                    ->join('tech_products p', 'p.id = r.product_id')
                    ->where('p.vendor_id', $vendor)->where('r.transfer_reference', $reservation['transfer_reference'])
                    ->whereIn('r.status', ['confirmed', 'collected'])->countAllResults();
                if ($used) {
                    throw new DomainException('مرجع التحويل مستخدم بالفعل في حجز مؤكد.');
                }
            }
            if ($next === 'collected') {
                $this->db->table('tech_products')->where('id', $reservation['product_id'])->where('stock >', 0)
                    ->set('stock', 'stock - 1', false)->update();
                if ($this->db->affectedRows() !== 1) {
                    throw new DomainException('الكمية غير كافية لتسجيل الاستلام.');
                }
            }
            $this->db->table('tech_reservations')->where('id', $reservation['id'])
                ->update(['status' => $next]);
        });
    }

    private function reservationQuery()
    {
        return $this->db->table('tech_reservations r')
            ->select('r.*, p.vendor_id, p.category, p.image_file, s.name AS store_name, s.city, s.address')
            ->select("(r.status = 'awaiting_transfer' AND r.expires_at <= UTC_TIMESTAMP()) AS expired", false)
            ->join('tech_products p', 'p.id = r.product_id')
            ->join('tech_stores s', 's.vendor_id = p.vendor_id');
    }

    private function holdCountSql(): string
    {
        return '(SELECT COUNT(*) FROM tech_reservations r WHERE r.product_id = p.id AND ' . self::ACTIVE_HOLD . ')';
    }

    private function held(int $id): int
    {
        return $this->db->table('tech_reservations r')->where('r.product_id', $id)
            ->where(self::ACTIVE_HOLD, null, false)->countAllResults();
    }

    private function lockStore(int $vendor): void
    {
        if (!$this->db->query('SELECT vendor_id FROM tech_stores WHERE vendor_id = ? FOR UPDATE', [$vendor])->getRowArray()) {
            throw new DomainException('سجّل بيانات المحل الأول.');
        }
    }

    private function lockProduct(int $id): ?array
    {
        return $this->db->query('SELECT * FROM tech_products WHERE id = ? FOR UPDATE', [$id])->getRowArray();
    }

    private function transaction(callable $operation): mixed
    {
        $this->db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        if (!$this->db->transException(true)->transBegin()) {
            throw new \RuntimeException('Could not start marketplace transaction.');
        }
        try {
            $result = $operation();
            if (!$this->db->transStatus() || !$this->db->transCommit()) {
                throw new \RuntimeException('Marketplace transaction failed.');
            }
            return $result;
        } catch (\Throwable $exception) {
            $this->db->transRollback();
            throw $exception;
        }
    }
}
