<?php

namespace Plugin\DataMigration43\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * 移行前(EC-CUBE 2.x)の URL を、EC-CUBE 4 の URL へ 301 で転送する。
 *
 * データ移行では商品 ID・カテゴリ ID がそのまま引き継がれるので、
 * 旧 URL の ID をそのまま新しい URL に当てはめられる。
 * 見つからなかった(404 になる)リクエストだけを見るので、今あるページには影響しない。
 */
class LegacyUrlRedirectListener implements EventSubscriberInterface
{
    /** 旧 URL のパス => [新しいルート名, 引き継ぐクエリ] */
    public const PAGE_MAP = [
        '/products/detail.php' => ['product_detail', []],
        '/products/list.php' => ['product_list', ['category_id', 'name', 'orderby', 'disp_number', 'pageno']],
        '/cart/index.php' => ['cart', []],
        '/cart/' => ['cart', []],
        '/mypage/index.php' => ['mypage', []],
        '/mypage/login.php' => ['mypage_login', []],
        '/entry/index.php' => ['entry', []],
        '/entry/kiyaku.php' => ['help_agreement', []],
        '/contact/index.php' => ['contact', []],
        '/abouts/index.php' => ['help_about', []],
        '/abouts/' => ['help_about', []],
        '/order/index.php' => ['help_tradelaw', []],
        '/order/' => ['help_tradelaw', []],
        '/guide/privacy.php' => ['help_privacy', []],
        '/guide/index.php' => ['help_guide', []],
        '/guide/' => ['help_guide', []],
    ];

    /** @var UrlGeneratorInterface */
    private $urlGenerator;

    public function __construct(UrlGeneratorInterface $urlGenerator)
    {
        $this->urlGenerator = $urlGenerator;
    }

    public static function getSubscribedEvents(): array
    {
        // EC-CUBE の 404 ページより先に動かす
        return [KernelEvents::EXCEPTION => ['onKernelException', 256]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->getThrowable() instanceof NotFoundHttpException) {
            return;
        }
        $request = $event->getRequest();
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return;
        }

        $url = $this->resolve($request->getPathInfo(), $request->query->all());
        if ($url === null) {
            return;
        }

        $event->setResponse(new RedirectResponse($url, 301));
    }

    /**
     * 旧 URL のパスとクエリから、転送先の URL を返す。転送しないときは null。
     */
    public function resolve(string $pathInfo, array $query): ?string
    {
        // 2.x を /html/ の下に置いていたお店の URL も受ける
        $path = preg_replace('#^/html(?=/)#', '', $pathInfo);

        if (!isset(self::PAGE_MAP[$path])) {
            return null;
        }
        [$route, $keep] = self::PAGE_MAP[$path];

        $params = [];
        if ($route === 'product_detail') {
            $id = $query['product_id'] ?? null;
            if (!is_string($id) || !ctype_digit($id) || (int) $id < 1) {
                return null;
            }
            $params['id'] = (int) $id;
        }
        foreach ($keep as $key) {
            if (isset($query[$key]) && is_string($query[$key]) && $query[$key] !== '') {
                $params[$key] = $query[$key];
            }
        }

        try {
            return $this->urlGenerator->generate($route, $params, UrlGeneratorInterface::ABSOLUTE_PATH);
        } catch (RoutingException $e) {
            return null;
        }
    }
}
