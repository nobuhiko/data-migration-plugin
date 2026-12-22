<?php

/*
 * DataMigration43 - データ移行プラグイン
 *
 * Copyright (c) Nobuhiko Kimoto
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Plugin\DataMigration43\Service;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Common\EccubeConfig;
use Eccube\Entity\Plugin;
use Symfony\Component\Routing\RouterInterface;

/**
 * 設定画面の「つながるプラグイン」.
 *
 * 一緒に入れると何が増えるかを、入っているか・入っていないかと一緒に見せる.
 * どれを並べるかは、外の一覧（CATALOG_URL の JSON）を 1 日に 1 回取りに行って決める. 新しいプラグインが出ても、こちらを出し直さずに並ぶ.
 * 取れないとき（外に出られないサーバーなど）は、プラグインに入れてある一覧（コントローラーの LINKS）で出す.
 * 外へは JSON を取りに行くだけで、お店の情報は送らない. 入っているかは、お店の中で調べる.
 *
 * umiushi-lab のプラグインに同じ形で入っている（もとは eccube-plugin-ci/shared/）. 直すときは、もとを直して写す.
 */
class PluginLinks
{
    const SELF = 'DataMigration43';
    const CATALOG_URL = 'https://umiushi-lab.com/ec-cube/plugin-links.json';
    const TTL = 86400;
    /** 取れなかったときは、1 時間は取りに行かない（設定画面を遅くしない） */
    const RETRY = 3600;
    const STORE_URL = 'https://www.ec-cube.net/products/detail.php?product_id=';

    /** @var EntityManagerInterface */
    protected $entityManager;
    /** @var RouterInterface */
    protected $router;
    /** @var EccubeConfig */
    protected $eccubeConfig;

    public function __construct(EntityManagerInterface $entityManager, RouterInterface $router, EccubeConfig $eccubeConfig)
    {
        $this->entityManager = $entityManager;
        $this->router = $router;
        $this->eccubeConfig = $eccubeConfig;
    }

    /**
     * @param array<int, array{code:string, name:string, gives:string, icon:string, route?:string, store?:int}> $links 外の一覧が取れないときに使う. route は、つながるのに要る相手のルート（古いバージョンには無いもの）
     *
     * @return array<int, array{code:string, name:string, gives:string, icon:string, state:string, store_url:string|null}> state は on（使える）・off（入っていない）・disabled（入っているが無効）・old（有効だがバージョンが古い）
     */
    public function build(array $links)
    {
        $remote = $this->remoteLinks();
        if ($remote !== null) {
            $links = $remote;
        }

        $result = [];
        foreach ($links as $link) {
            /** @var Plugin|null $Plugin */
            $Plugin = $this->entityManager->getRepository(Plugin::class)->findOneBy(['code' => $link['code']]);
            $link['state'] = !$Plugin ? 'off' : ($Plugin->isEnabled() ? 'on' : 'disabled');
            if ($link['state'] === 'on' && !empty($link['route']) && !$this->router->getRouteCollection()->get($link['route'])) {
                $link['state'] = 'old';
            }
            $link['store_url'] = !empty($link['store']) ? self::STORE_URL.(int) $link['store'] : null;
            // 使えるものは、カードからそのプラグインの設定の画面へ(プラグイン一覧の「設定」と同じ名前の決まり)
            $config = \Symfony\Component\DependencyInjection\Container::underscore($link['code']).'_admin_config';
            $link['config_url'] = $link['state'] === 'on' && $this->router->getRouteCollection()->get($config) ? $this->router->generate($config) : null;
            $result[] = $link;
        }
        // 使えるものを先に
        usort($result, function ($a, $b) {
            return ($a['state'] === 'on' ? 0 : 1) - ($b['state'] === 'on' ? 0 : 1);
        });

        return $result;
    }

    /**
     * 外の一覧から、このプラグインの相手を取り出す. 取れない・形が違うときは null.
     *
     * @return array|null
     */
    protected function remoteLinks()
    {
        $data = $this->catalog();
        if (!is_array($data) || !isset($data['links'][self::SELF]) || !is_array($data['links'][self::SELF])) {
            return null;
        }
        $plugins = isset($data['plugins']) && is_array($data['plugins']) ? $data['plugins'] : [];

        $links = [];
        foreach ($data['links'][self::SELF] as $row) {
            $code = is_array($row) && isset($row['code']) ? $row['code'] : null;
            if (!is_string($code) || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $code) || !isset($plugins[$code]) || !is_array($plugins[$code])) {
                continue;
            }
            $p = $plugins[$code];
            $link = [
                'code' => $code,
                'name' => $this->text(isset($p['name']) ? $p['name'] : null),
                'gives' => $this->text(isset($row['gives']) ? $row['gives'] : null),
                'icon' => isset($p['icon']) && is_string($p['icon']) && preg_match('/^fa-[a-z0-9-]{1,40}$/', $p['icon']) ? $p['icon'] : 'fa-puzzle-piece',
            ];
            if ($link['name'] === '' || $link['gives'] === '') {
                continue;
            }
            if (isset($row['route']) && is_string($row['route']) && preg_match('/^[a-z0-9_]{1,100}$/', $row['route'])) {
                $link['route'] = $row['route'];
            }
            if (isset($p['store']) && is_int($p['store']) && $p['store'] > 0) {
                $link['store'] = $p['store'];
            }
            $links[] = $link;
        }

        return $links ?: null;
    }

    /**
     * @param mixed $v
     *
     * @return string
     */
    protected function text($v)
    {
        return is_string($v) ? mb_substr(trim($v), 0, 60) : '';
    }

    /**
     * 外の一覧（1 日置いておく）. 取れなければ前に取ったもの、それも無ければ null.
     *
     * @return array|null
     */
    protected function catalog()
    {
        $file = rtrim((string) $this->eccubeConfig->get('kernel.cache_dir'), '/').'/../umiushi-plugin-links.json';
        $stamp = $file.'.tried';
        $cached = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

        $fresh = is_file($file) && filemtime($file) > time() - self::TTL;
        $tried = is_file($stamp) && filemtime($stamp) > time() - self::RETRY;
        if ($fresh || $tried || !ini_get('allow_url_fopen')) {
            return is_array($cached) ? $cached : null;
        }

        @touch($stamp);
        $context = stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => false, 'header' => "Accept: application/json\r\n"]]);
        $body = @file_get_contents(self::CATALOG_URL, false, $context, 0, 200000);
        $data = is_string($body) ? json_decode($body, true) : null;
        if (is_array($data) && isset($data['version']) && (int) $data['version'] === 1) {
            @file_put_contents($file, $body, LOCK_EX);

            return $data;
        }

        return is_array($cached) ? $cached : null;
    }
}
