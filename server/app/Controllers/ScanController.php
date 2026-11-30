<?php

namespace App\Controllers;

use App\Libraries\Scan\LabelScan;
use App\Libraries\Scan\ScanLimit;
use CodeIgniter\HTTP\ResponseInterface;
use Webweaver\Core\Libraries\Files\FileUpload;

/** `POST /scan`: the label as a raw JPEG, header `X-Content-SHA256` (docs/spec/02-api.md §8). */
class ScanController extends AppController
{
    public function scan(): ResponseInterface
    {
        $bytes = (string) ($this->request->getBody() ?? '');
        $check = FileUpload::check($bytes, $this->request->getHeaderLine('X-Content-SHA256'));
        if ($check['error'] !== null) {
            return $this->fail($check['status'], $check['error']);
        }

        return $this->attempt(function () use ($bytes): ResponseInterface {
            try {
                return $this->json((new LabelScan($this->userId(), service('labelReader')))->scan($bytes));
            } catch (ScanLimit $limit) {
                return $this->fail(429, 'scan_limit')->setHeader('Retry-After', (string) max(1, $limit->retryAfter));
            }
        });
    }
}
