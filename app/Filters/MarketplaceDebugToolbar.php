<?php

namespace App\Filters;

use CodeIgniter\Filters\DebugToolbar;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

class MarketplaceDebugToolbar extends DebugToolbar
{
    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        $path = trim($request->getUri()->getPath(), '/');
        if ($path === 'tech' || str_starts_with($path, 'tech/')
            || $path === 'partner/tech-market' || str_starts_with($path, 'partner/tech-market/')) {
            return null;
        }
        return parent::after($request, $response, $arguments);
    }
}
