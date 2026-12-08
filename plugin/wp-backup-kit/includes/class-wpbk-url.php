<?php
defined('ABSPATH') || exit;

/**
 * 站点地址 → 占位符 的编解码。
 *
 * 备份时把源站地址写成 __WPBK_HOME__，恢复时写成目标站地址（自动、不弹框）。
 * 铁律：PHP 序列化数据必须 unserialize → 递归替换 → serialize。
 *      直接 str_replace 会改动字符串长度而不改 s:N 的长度前缀，整条 option 直接报废。
 * 宁可漏替一个字段，也绝不写坏一条数据：unserialize 失败一律原样返回并计数。
 */
class WPBK_Url
{
    const MARK = '__WPBK_HOME__';

    /** 本进程内编码/解码统计（给 job 汇报用） */
    public static $stat = ['enc_fields' => 0, 'enc_strings' => 0, 'skip' => 0, 'dec_fields' => 0];

    /**
     * 源站地址的各种写法，长串在前（否则短串先替换会留下残渣）。
     * 只收「一定是本站地址」的形态，裸域名单独用带边界的正则处理。
     */
    public static function needles($url = '')
    {
        $url = untrailingslashit($url !== '' ? $url : home_url());
        if ($url === '') {
            return [];
        }
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        $list = [$url];

        foreach (['http', 'https'] as $sch) {
            $u = preg_replace('#^https?://#i', $sch . '://', $url);
            if ($u) {
                $list[] = $u;
            }
        }
        if ($host !== '') {
            $bare = preg_replace('#^www\.#i', '', $host);
            foreach ($list as $u) {
                if ($bare !== $host) {
                    $list[] = str_replace('://' . $host, '://' . $bare, $u);
                }
                $list[] = str_replace('://' . $bare, '://www.' . $bare, $u);
            }
            // 协议相对写法 //site.com/path
            foreach ($list as $u) {
                $p = wp_parse_url($u, PHP_URL_PATH);
                $list[] = '//' . $host . (string) $p;
            }
        }
        $list = array_values(array_unique(array_filter($list, 'strlen')));

        // JSON 里被转义成 https:\/\/site.com 的形态（Elementor、各类 config 常见）
        $json = [];
        foreach ($list as $u) {
            $json[] = str_replace('/', '\/', $u);
        }
        $list = array_merge($list, $json);

        usort($list, function ($a, $b) {
            return strlen($b) <=> strlen($a);
        });
        return $list;
    }

    /** 裸域名（不带 scheme）：带边界，跳过邮箱与已经是域名一部分的位置 */
    public static function host_regex($url = '')
    {
        $url = untrailingslashit($url !== '' ? $url : home_url());
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        if ($host === '') {
            return null;
        }
        $bare = preg_replace('#^www\.#i', '', $host);
        return '~(?<![\w.@/-])(' . preg_quote($host, '~') . '|' . preg_quote($bare, '~') . ')(?![\w.-])~i';
    }

    public static function encode($v, array $needles, $host_re = null, array $subs = [], $subs_base = null)
    {
        if (!is_string($v) || $v === '') {
            return $v;
        }
        $hit = self::may_contain($v, $needles, $host_re);
        // 图片改名表只对「确实提到某个图片路径」的值生效；否则整体跳过，非克隆档零开销
        $sub = !empty($subs) && self::maybe_sub($v);
        if (!$hit && !$sub) {
            return $v;
        }
        // 两个改写都必须在「序列化递归到叶子字符串」之后做：
        // jpg→webp 会改变长度，直接对 s:17:"a.jpg" 整串替换会把序列化头弄坏，
        // 恢复后 unserialize 失败 → 附件元数据整个丢失（媒体库缩略图/srcset 挂掉）。
        $fn = function ($s) use ($needles, $host_re, $hit, $subs, $subs_base, $sub) {
            if ($hit) {
                $s = self::replace($s, $needles, self::MARK, $host_re);
            }
            if ($sub) {
                $s = WPBK_WebP::rewrite($s, $subs, $subs_base);
            }
            return $s;
        };
        if (self::is_serial($v)) {
            return self::map_serialized($v, $fn, 'enc');
        }
        self::$stat['enc_strings']++;
        return $fn($v);
    }

    /** 值里是否存在形如 xxx.jpg 的图片引用（便宜的门槛，避免无谓的序列化往返） */
    private static function maybe_sub($v)
    {
        return (bool) preg_match('#[A-Za-z0-9_\-./\\\\]+\.(?:jpe?g|png|gif|bmp|tiff?)#i', $v);
    }

    public static function decode($v, $target, array $needles = [])
    {
        if (!is_string($v) || strpos($v, self::MARK) === false) {
            return $v;
        }
        $target = untrailingslashit((string) $target);
        if (self::is_serial($v)) {
            return self::map_serialized($v, function ($s) use ($target) {
                return str_replace(self::MARK, $target, $s);
            }, 'dec');
        }
        self::$stat['dec_fields']++;
        return str_replace(self::MARK, $target, $v);
    }

    /* ---------- 内部 ---------- */

    private static function may_contain($v, array $needles, $host_re)
    {
        foreach ($needles as $n) {
            if (strpos($v, $n) !== false) {
                return true;
            }
        }
        if ($host_re) {
            // JSON 转义形态也算
            return (bool) preg_match($host_re, $v);
        }
        return false;
    }

    private static function replace($s, array $needles, $mark, $host_re = null)
    {
        $out = str_replace($needles, $mark, $s);
        if ($host_re) {
            $out = preg_replace($host_re, $mark, $out);
        }
        return $out;
    }

    private static function is_serial($v)
    {
        if (!is_string($v) || $v === '') {
            return false;
        }
        $a = $v[0];
        if ($a !== 's' && $a !== 'a' && $a !== 'O' && $a !== 'b' && $a !== 'i' && $a !== 'd' && $a !== 'N') {
            return false;
        }
        if ($a === 'N') {
            return $v === 'N;';
        }
        // WP 自带判断最准，但老版本可能没加载
        if (function_exists('is_serialized') && is_serialized($v)) {
            return true;
        }
        return (bool) preg_match('/^(?:[aOsbid]:|N;)/', $v);
    }

    /** 序列化值：递归替换后重新序列化；失败就原样返回，绝不写坏 */
    private static function map_serialized($v, callable $fn, $mode)
    {
        $u = @unserialize($v, ['allowed_classes' => true]);
        if ($u === false && trim($v) !== 'b:0;' && $v !== 'N;') {
            self::$stat['skip']++;
            return $v;
        }
        if (self::has_incomplete($u, 0)) {
            self::$stat['skip']++;
            return $v;
        }
        $u = self::walk($u, $fn);
        $out = @serialize($u);
        if (!is_string($out) || $out === '') {
            self::$stat['skip']++;
            return $v;
        }
        self::$stat[$mode . '_fields']++;
        return $out;
    }

    private static function has_incomplete($v, $depth)
    {
        if ($depth > 24) {
            return true;
        }
        if ($v instanceof __PHP_Incomplete_Class) {
            return true;
        }
        if (is_array($v)) {
            foreach ($v as $x) {
                if (self::has_incomplete($x, $depth + 1)) {
                    return true;
                }
            }
        } elseif (is_object($v)) {
            foreach (get_object_vars($v) as $x) {
                if (self::has_incomplete($x, $depth + 1)) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function walk($v, callable $fn)
    {
        if (is_string($v)) {
            return $fn($v);
        }
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                $v[$k] = self::walk($x, $fn);
            }
            return $v;
        }
        if (is_object($v) && !$v instanceof __PHP_Incomplete_Class) {
            foreach (get_object_vars($v) as $k => $x) {
                $v->$k = self::walk($x, $fn);
            }
        }
        return $v;
    }

    /**
     * 改写一条 INSERT 语句里的所有字符串值（恢复端用）。
     * 必须逐值处理：整条 SQL 做 str_replace 会把序列化长度前缀改坏。
     */
    public static function rewrite_insert($stmt, $target, &$changed = null)
    {
        if (stripos($stmt, 'INSERT INTO') !== 0) {
            return $stmt;
        }
        if (strpos($stmt, self::MARK) === false) {
            return $stmt;
        }
        $out = '';
        $i = 0;
        $n = strlen($stmt);
        // 复制到 VALUES 之前的头部
        $pos = stripos($stmt, 'VALUES');
        if ($pos === false) {
            return $stmt;
        }
        $out = substr($stmt, 0, $pos + 6);
        $i = $pos + 6;
        $in_str = false;
        $buf = '';
        while ($i < $n) {
            $c = $stmt[$i];
            if (!$in_str) {
                if ($c === "'") {
                    $in_str = true;
                    $buf = '';
                } else {
                    $out .= $c;
                }
                $i++;
                continue;
            }
            // 字符串内：处理转义
            if ($c === '\\' && $i + 1 < $n) {
                $buf .= $c . $stmt[$i + 1];
                $i += 2;
                continue;
            }
            if ($c === "'") {
                $plain = stripslashes($buf);
                $new = self::decode($plain, $target);
                if ($new !== $plain) {
                    if ($changed !== null) {
                        $changed++;
                    }
                    // 写回 SQL 字面量：用 addslashes 与 dump 端保持同一种转义风格
                    $out .= "'" . addslashes($new) . "'";
                } else {
                    $out .= "'" . $buf . "'";
                }
                $in_str = false;
                $i++;
                continue;
            }
            $buf .= $c;
            $i++;
        }
        return $out;
    }

    /**
     * 自检：用假域名验证编解码，不碰真实数据。
     * 返回 [['case'=>..,'ok'=>bool,'detail'=>..], ...]，全 ok 才算编解码可信。
     */
    public static function selftest()
    {
        $out = [];
        $site = 'https://test.example.com';
        $n = self::needles($site);
        $re = self::host_regex($site);
        $m = self::MARK;

        // 1) 普通字符串
        $src = 'see ' . $site . '/wp-content/a.png now';
        $enc = self::encode($src, $n, $re);
        $dec = self::decode($enc, $site);
        $out[] = [
            'case' => '普通字符串',
            'ok' => $enc === 'see ' . $m . '/wp-content/a.png now' && $dec === $src,
            'detail' => $enc,
        ];

        // 2) PHP 序列化（长度前缀必须重算，否则 unserialize 直接失败）
        $ser = serialize(['url' => $site . '/x', 'n' => 1, 'list' => [$site . '/y']]);
        $encs = self::encode($ser, $n, $re);
        $un = @unserialize($encs);
        $out[] = [
            'case' => 'PHP 序列化递归',
            'ok' => is_array($un) && ($un['url'] ?? '') === $m . '/x' && ($un['list'][0] ?? '') === $m . '/y',
            'detail' => substr($encs, 0, 120),
        ];

        // 3) JSON 里的转义斜杠形态
        $json = json_encode(['u' => $site . '/z.jpg']);
        $encj = self::encode($json, $n, $re);
        $jd = json_decode($encj, true);
        $out[] = [
            'case' => 'JSON 转义形态',
            'ok' => is_array($jd) && ($jd['u'] ?? '') === $m . '/z.jpg',
            'detail' => $encj,
        ];

        // 4) 恢复端逐值改写 INSERT（序列化值长度会变，必须仍可解）
        $serialized = serialize(['u' => $m . '/a?x=1&y=2', 't' => '中文内容']);
        $sql = "INSERT INTO `wp_options` VALUES (1,'opt','" . addslashes($serialized) . "')";
        $ch = 0;
        $new = self::rewrite_insert($sql, 'https://new.example.com', $ch);
        $ok = $ch === 1 && preg_match("~VALUES \\(1,'opt','(.*)'\\)$~s", $new, $mt);
        $val = $ok ? stripslashes($mt[1]) : '';
        $uv = @unserialize($val);
        $out[] = [
            'case' => '恢复端 INSERT 改写',
            'ok' => $ok && is_array($uv) && ($uv['u'] ?? '') === 'https://new.example.com/a?x=1&y=2' && ($uv['t'] ?? '') === '中文内容',
            'detail' => '改写 ' . $ch . ' 个值',
        ];

        // 5) 子目录安装不被吃掉
        $sub = 'https://sub.example.com/blog/post';
        $n2 = self::needles('https://sub.example.com/blog');
        $e2 = self::encode($sub, $n2, self::host_regex('https://sub.example.com/blog'));
        $out[] = [
            'case' => '子目录安装',
            'ok' => $e2 === $m . '/post',
            'detail' => $e2,
        ];

        // 6) 邮箱里的域名不许误伤
        $mail = 'admin@test.example.com 和 ' . $site . '/x';
        $e3 = self::encode($mail, $n, $re);
        $out[] = [
            'case' => '邮箱不误伤',
            'ok' => strpos($e3, 'admin@test.example.com') !== false && strpos($e3, $m . '/x') !== false,
            'detail' => $e3,
        ];

        return $out;
    }
}
