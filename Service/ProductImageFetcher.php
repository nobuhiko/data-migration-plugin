<?php

namespace Plugin\DataMigration43\Service;

use Doctrine\DBAL\Connection;
use Eccube\Common\EccubeConfig;

/**
 * 商品画像の登録(dtb_product_image)はあるのに、ファイルが置かれていない画像を、
 * 旧サイトの公開されている URL から取ってきて置く。
 *
 * - 取りに行くのは、登録にある名前だけ。名前は英数字と . _ - だけ、拡張子は画像だけ
 * - 置いてあるファイルは上書きしない
 * - 中身が画像でなければ置かない。大きさにも上限がある
 */
class ProductImageFetcher
{
    public const MAX_BYTES = 20 * 1024 * 1024;
    public const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /** @var EccubeConfig */
    private $eccubeConfig;

    /** @var callable|null テストで差し替える */
    private $downloader;

    public function __construct(EccubeConfig $eccubeConfig)
    {
        $this->eccubeConfig = $eccubeConfig;
    }

    /**
     * @param callable $downloader function (string $url): ?string  取れなければ null
     */
    public function setDownloader(callable $downloader): void
    {
        $this->downloader = $downloader;
    }

    public function getSaveImageDir(): string
    {
        return rtrim((string) $this->eccubeConfig['eccube_save_image_dir'], '/');
    }

    /**
     * 旧サイトの save_image の URL を整える。http(s) でなければ null。
     */
    public static function normalizeBaseUrl(string $url): ?string
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (!$parts || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }
        if (isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        return rtrim($url, '/') . '/';
    }

    public static function isSafeFileName(string $name): bool
    {
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $name) || strpos($name, '..') !== false) {
            return false;
        }

        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::ALLOWED_EXTENSIONS, true);
    }

    /**
     * 登録はあるのに置かれていない画像の名前。
     *
     * @return string[]
     */
    public function findMissing(Connection $em): array
    {
        $dir = $this->getSaveImageDir();
        $missing = [];
        foreach ($em->fetchFirstColumn('SELECT DISTINCT file_name FROM dtb_product_image ORDER BY file_name') as $name) {
            $name = (string) $name;
            if ($name === '' || !self::isSafeFileName($name)) {
                continue;
            }
            if (!is_file($dir . '/' . $name)) {
                $missing[] = $name;
            }
        }

        return $missing;
    }

    /**
     * 足りない画像を、最大 $limit 枚取ってくる。
     *
     * @return array{fetched: int, failed: string[], remaining: int}
     */
    public function fetchMissing(Connection $em, string $baseUrl, int $limit = 30, array $skip = []): array
    {
        $baseUrl = self::normalizeBaseUrl($baseUrl);
        if ($baseUrl === null) {
            throw new \InvalidArgumentException('旧サイトの URL は http:// か https:// で始まる形で入れてください。');
        }
        $dir = $this->getSaveImageDir();
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new \RuntimeException('画像の置き場所に書き込めません: ' . $dir);
        }

        $skip = array_flip($skip);
        $targets = array_values(array_filter($this->findMissing($em), function ($name) use ($skip) {
            return !isset($skip[$name]);
        }));

        $fetched = 0;
        $failed = [];
        foreach (array_slice($targets, 0, $limit) as $name) {
            $body = $this->download($baseUrl . rawurlencode($name));
            if ($body === null || !$this->isImage($body)) {
                $failed[] = $name;
                continue;
            }
            $tmp = $dir . '/.dm43_' . bin2hex(random_bytes(6));
            if (file_put_contents($tmp, $body) === false || !rename($tmp, $dir . '/' . $name)) {
                @unlink($tmp);
                $failed[] = $name;
                continue;
            }
            $fetched++;
        }

        return [
            'fetched' => $fetched,
            'failed' => $failed,
            'remaining' => max(0, count($targets) - $fetched - count($failed)),
        ];
    }

    private function isImage(string $body): bool
    {
        if ($body === '' || strlen($body) > self::MAX_BYTES) {
            return false;
        }
        $info = @getimagesizefromstring($body);
        if ($info !== false) {
            return true;
        }
        // getimagesize が webp を読めない古い PHP 向け
        return strncmp($body, 'RIFF', 4) === 0 && substr($body, 8, 4) === 'WEBP';
    }

    private function download(string $url): ?string
    {
        if ($this->downloader !== null) {
            return ($this->downloader)($url);
        }
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('PHP の curl が使えないので、画像を取りに行けません。FTP で写してください。');
        }

        $ch = curl_init($url);
        $buffer = '';
        $tooLarge = false;
        curl_setopt_array($ch, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_USERAGENT => 'DataMigration43 image fetcher',
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$buffer, &$tooLarge) {
                if (strlen($buffer) + strlen($chunk) > self::MAX_BYTES) {
                    $tooLarge = true;

                    return 0; // 止める
                }
                $buffer .= $chunk;

                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($ok === false || $tooLarge || $status !== 200) {
            return null;
        }

        return $buffer;
    }
}
