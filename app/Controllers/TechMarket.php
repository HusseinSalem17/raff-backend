<?php

namespace App\Controllers;

use App\Models\TechMarketplace;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use DomainException;
use Psr\Log\LoggerInterface;

class TechMarket extends BaseController
{
    private TechMarketplace $market;

    public function initController(RequestInterface $request, ResponseInterface $response, LoggerInterface $logger)
    {
        if (!service('router')->getMatchedRoute()) {
            throw PageNotFoundException::forPageNotFound();
        }
        parent::initController($request, $response, $logger);
        $this->market = new TechMarketplace(db_connect(null, false));
        if ($this->request->getGet('surface') === 'ios') {
            session()->set('tech_embedded', true);
        }
    }

    public function catalog()
    {
        $category = $this->getString('category');
        $search = mb_substr($this->getString('q'), 0, 120);
        $page = filter_var($this->getString('page'), FILTER_VALIDATE_INT, [
            'options' => ['default' => 1, 'min_range' => 1, 'max_range' => 100000],
        ]);
        $products = $this->market->catalog($category, $search, null, $page);
        return $this->page('catalog', [
            'category' => $category, 'search' => $search, 'page' => $page,
            'hasNext' => count($products) > TechMarketplace::PAGE_SIZE,
            'products' => array_slice($products, 0, TechMarketplace::PAGE_SIZE),
        ]);
    }

    public function product(int $id)
    {
        $product = $this->market->catalog('', '', $id)[0] ?? null;
        if (!$product) {
            throw PageNotFoundException::forPageNotFound();
        }
        return $this->page('product', ['product' => $product]);
    }

    public function reserve(int $id)
    {
        $name = $this->postString('name');
        $phone = preg_replace('/[\s-]+/', '', $this->postString('phone'));
        $phone = preg_replace('/^(?:\+20|0020)(?=1)/', '0', $phone);
        return $this->attempt("tech/product/$id", function () use ($id, $name, $phone) {
            if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || !preg_match('/^01[0125]\d{8}$/D', $phone)) {
                throw new DomainException('اكتب اسمك ورقم موبايل مصري صالح.');
            }
            $reference = $this->market->reserve($id, $name, $phone);
            return "tech/reservation/$reference";
        });
    }

    public function reservation(string $reference)
    {
        $reservation = $this->market->reservation($reference);
        if (!$reservation) {
            throw PageNotFoundException::forPageNotFound();
        }
        return $this->page('reservation', ['reservation' => $reservation]);
    }

    public function transfer(string $reference)
    {
        return $this->attempt("tech/reservation/$reference", function () use ($reference) {
            $transfer = $this->postString('transfer_reference');
            if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N}._\/-]{2,99}$/uD', $transfer)) {
                throw new DomainException('اكتب مرجع التحويل من الإيصال.');
            }
            $this->market->submitTransfer($reference, $transfer);
        });
    }

    public function vendor()
    {
        if (!$this->isLoggedIn || !$this->userIsPartner) {
            return redirect()->to(site_url('partner/login'));
        }
        $vendor = (int) $this->userId;
        $approved = $this->approved($vendor);
        $store = $approved ? $this->market->store($vendor) : null;
        $products = $store ? $this->market->inventory($vendor) : [];
        $edit = filter_var($this->getString('edit'), FILTER_VALIDATE_INT);
        $selected = null;
        foreach ($products as $product) {
            if ((int) $product['id'] === $edit) {
                $selected = $product;
                break;
            }
        }
        return $this->page('vendor', [
            'approved' => $approved, 'store' => $store, 'products' => $products,
            'selected' => $selected, 'reservations' => $store ? $this->market->vendorReservations($vendor) : [],
        ]);
    }

    public function saveStore()
    {
        return $this->vendorAction(function (int $vendor) {
            $this->market->saveStore($vendor, [
                'name' => $this->required('name', 140),
                'city' => $this->required('city', 100),
                'address' => $this->required('address', 255),
                'transfer_instructions' => $this->required('transfer_instructions', 500),
            ]);
        });
    }

    public function saveProduct()
    {
        return $this->vendorAction(function (int $vendor) {
            $category = $this->postString('category');
            $price = $this->number('price_egp', 2, 10000000);
            $deposit = $this->number('deposit_egp', 1, $price - 1);
            if (!isset(TechMarketplace::CATEGORIES[$category])) {
                throw new DomainException('اختار قسم المنتج.');
            }
            $id = $this->number('id', 0, PHP_INT_MAX);
            $fields = [
                'sku' => $this->required('sku', 64),
                'name' => $this->required('name', 150),
                'category' => $category,
                'description' => $this->required('description', 500),
                'price_egp' => $price,
                'deposit_egp' => $deposit,
                'stock' => $this->number('stock', 0, 1000000),
                'active' => $this->postString('active') === '1' ? 1 : 0,
            ];
            $image = $this->storeProductImage();
            if ($image !== null) {
                $fields['image_file'] = $image;
            }
            try {
                $this->market->saveProduct($vendor, $id, $fields);
            } catch (\Throwable $error) {
                if ($image !== null) {
                    unlink(FCPATH . 'public/uploads/tech-products/' . $image);
                }
                throw $error;
            }
        }, 'partner/tech-market?edit=' . rawurlencode($this->postString('id')));
    }

    public function updateReservation(string $reference)
    {
        return $this->vendorAction(function (int $vendor) use ($reference) {
            $this->market->updateReservation($vendor, $reference, $this->postString('action'));
        });
    }

    private function storeProductImage(): ?string
    {
        $upload = $this->request->getFile('image');
        if (!$upload || $upload->getError() === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if (!$upload->isValid() || $upload->getSize() > 2 * 1024 * 1024) {
            throw new DomainException('اختار صورة لا تزيد عن ٢ ميجابايت.');
        }

        $extension = match ($upload->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => null,
        };
        $size = @getimagesize($upload->getTempName());
        if ($extension === null || !$size || max($size[0], $size[1]) > 5000) {
            throw new DomainException('اختار صورة JPEG أو PNG أو WebP بحجم مناسب.');
        }
        $directory = FCPATH . 'public/uploads/tech-products';
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new DomainException('تعذر تجهيز مساحة لحفظ الصورة.');
        }
        $name = bin2hex(random_bytes(16)) . '.' . $extension;
        try {
            $upload->move($directory, $name);
        } catch (\CodeIgniter\HTTP\Exceptions\HTTPException $error) {
            throw new DomainException('تعذر حفظ صورة المنتج. جرّب مرة تانية.', 0, $error);
        }
        return $name;
    }

    private function approved(int $vendor): bool
    {
        return db_connect()->table('partner_details pd')
            ->join('users u', 'u.id = pd.partner_id')
            ->where(['pd.partner_id' => $vendor, 'pd.is_approved' => 1, 'u.active' => 1])
            ->countAllResults() > 0;
    }

    private function vendorAction(callable $action, string $fallback = 'partner/tech-market')
    {
        if (!$this->isLoggedIn || !$this->userIsPartner || !$this->approved((int) $this->userId)) {
            return $this->response->setStatusCode(403);
        }
        return $this->attempt($fallback, function () use ($action) {
            $action((int) $this->userId);
            session()->setFlashdata('tech_notice', 'تم حفظ التغيير.');
            return 'partner/tech-market';
        });
    }

    private function attempt(string $fallback, callable $action)
    {
        try {
            return redirect()->to(site_url($action() ?? $fallback))->withCookies()->setStatusCode(303);
        } catch (\Throwable $exception) {
            @file_put_contents(FCPATH . 'public/debug_tech.log', date('c') . ' ' . get_class($exception) . ': ' . $exception->getMessage() . "\n", FILE_APPEND);
            session()->setFlashdata('tech_error', $exception->getMessage());
            return redirect()->to(site_url($fallback))->withCookies()->setStatusCode(303);
        }
    }

    private function page(string $screen, array $data)
    {
        $this->response->setHeader('Referrer-Policy', 'no-referrer')->noCache();
        return view('tech_market/index', [
            'screen' => $screen, 'categories' => TechMarketplace::CATEGORIES,
            'embedded' => session()->get('tech_embedded') === true,
            'error' => session()->getFlashdata('tech_error'), 'notice' => session()->getFlashdata('tech_notice'),
        ] + $data);
    }

    private function required(string $field, int $max): string
    {
        $value = $this->postString($field);
        if ($value === '' || mb_strlen($value) > $max) {
            throw new DomainException('راجع الحقول المطلوبة والحد الأقصى لكل حقل.');
        }
        return $value;
    }

    private function number(string $field, int $min, int $max): int
    {
        $value = filter_var($this->postString($field), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $min, 'max_range' => $max],
        ]);
        if ($value === false) {
            throw new DomainException('راجع السعر والمقدم والكمية. المقدم لازم يكون أقل من السعر.');
        }
        return $value;
    }

    private function postString(string $field): string
    {
        $value = $this->request->getPost($field);
        return is_string($value) ? trim($value) : '';
    }

    private function getString(string $field): string
    {
        $value = $this->request->getGet($field);
        return is_string($value) ? trim($value) : '';
    }
}
