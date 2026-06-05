<?php
/**
 * Plugin Name: WP Performance Profiler
 * Plugin URI:  https://inaser.ir/WP-Performance-Profiler
 * Description: تحلیل زمان اجرا، مصرف حافظه و کوئری‌های دیتابیس برای شناسایی پلاگین‌های سنگین — فقط برای ادمین وردپرس.
 * Version:     1.2.0
 * Author:      inaser.ir
 * Author URI:  https://inaser.ir
 * Text Domain: wp-performance-profiler
 * License:     GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) exit;

/* ═══════════════════════════════════════════════
   فقط برای ادمین‌های لاگین‌شده اجرا می‌شود
   هیچ تأثیری روی بازدیدکنندگان عادی ندارد
═══════════════════════════════════════════════ */
if ( ! defined( 'WP_ADMIN' ) && ! ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
    // فقط در فرانت‌اند برای ادمین فعال باشد
    add_action( 'init', function () {
        if ( ! current_user_can( 'manage_options' ) ) return;
        WpPerformanceProfiler::get_instance()->init_frontend();
    }, 1 );
}

add_action( 'plugins_loaded', [ 'WpPerformanceProfiler', 'get_instance' ], 0 );
add_action( 'admin_menu',     [ 'WpPerformanceProfiler', 'register_menu' ] );


class WpPerformanceProfiler {

    private static $instance = null;
    private array  $snapshots = [];   // [plugin_slug => [time_before, mem_before, queries_before]]
    private array  $results   = [];   // [plugin_slug => [time, memory_delta, queries]]
    private float  $page_start_time;
    private int    $page_start_mem;
    private int    $page_start_queries;

    public static function get_instance(): self {
        if ( ! self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->page_start_time    = microtime( true );
        $this->page_start_mem     = memory_get_usage();
        $this->page_start_queries = defined( 'SAVEQUERIES' ) && SAVEQUERIES
            ? count( $GLOBALS['wpdb']->queries ?? [] )
            : 0;
    }

    /* ──────────────────────────────────────────
       Hook کردن قبل و بعد از هر پلاگین
    ────────────────────────────────────────── */
    public function init_frontend(): void {
        add_action( 'pre_option_active_plugins', [ $this, 'hook_plugins' ] );
    }

    public function hook_plugins( $plugins ) {
        if ( ! is_array( $plugins ) ) return $plugins;

        foreach ( $plugins as $plugin_file ) {
            $slug = sanitize_key( dirname( $plugin_file ) ?: $plugin_file );

            // قبل از include پلاگین
            add_action( "activate_{$plugin_file}", function () use ( $slug ) {
                $this->snapshot_before( $slug );
            } );
        }

        // روش دقیق‌تر: hook روی all_plugins و include_plugin
        add_filter( 'plugin_action_links', function ( $links, $plugin_file ) {
            return $links;
        }, 10, 2 );

        return $plugins;
    }

    private function snapshot_before( string $slug ): void {
        global $wpdb;
        $this->snapshots[ $slug ] = [
            'time'    => microtime( true ),
            'mem'     => memory_get_usage(),
            'queries' => defined( 'SAVEQUERIES' ) && SAVEQUERIES
                ? count( $wpdb->queries ?? [] )
                : 0,
        ];
    }

    private function snapshot_after( string $slug ): void {
        if ( ! isset( $this->snapshots[ $slug ] ) ) return;
        global $wpdb;

        $before = $this->snapshots[ $slug ];
        $this->results[ $slug ] = [
            'time_ms'  => round( ( microtime( true ) - $before['time'] ) * 1000, 3 ),
            'mem_kb'   => round( ( memory_get_usage() - $before['mem'] ) / 1024, 1 ),
            'queries'  => defined( 'SAVEQUERIES' ) && SAVEQUERIES
                ? count( $wpdb->queries ?? [] ) - $before['queries']
                : 'N/A (SAVEQUERIES off)',
        ];
    }

    /* ──────────────────────────────────────────
       روش دقیق‌تر: استفاده از mu-plugin timing
       این تابع از صفحه ادمین فراخوانی می‌شود
    ────────────────────────────────────────── */
    public static function collect_timing_data(): array {
        global $wpdb;

        $active_plugins = get_option( 'active_plugins', [] );
        $results        = [];

        foreach ( $active_plugins as $plugin_file ) {
            $plugin_data = get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin_file, false, false );
            $slug        = sanitize_key( dirname( $plugin_file ) ?: basename( $plugin_file, '.php' ) );

            // اگر داده زمان‌سنجی داریم
            $timing = get_option( 'rp_timing_' . $slug, null );

            $results[ $plugin_file ] = [
                'name'    => $plugin_data['Name']    ?? $plugin_file,
                'version' => $plugin_data['Version'] ?? '—',
                'slug'    => $slug,
                'file'    => $plugin_file,
                'timing'  => $timing,
            ];
        }

        return $results;
    }

    /* ──────────────────────────────────────────
       صفحه ادمین
    ────────────────────────────────────────── */
    public static function register_menu(): void {
        add_management_page(
            'Wp Performance Profiler',
            '🔍 Wp Profiler',
            'manage_options',
            'wp-performance-profiler',
            [ self::get_instance(), 'render_admin_page' ]
        );
    }

    public function render_admin_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;

        global $wpdb;

        // فعال کردن SAVEQUERIES اگر نیاز است
        $savequeries_active = defined( 'SAVEQUERIES' ) && SAVEQUERIES;

        // جمع‌آوری اطلاعات
        $active_plugins     = get_option( 'active_plugins', [] );
        $plugin_data_list   = [];

        foreach ( $active_plugins as $plugin_file ) {
            $full_path = WP_PLUGIN_DIR . '/' . $plugin_file;
            if ( ! file_exists( $full_path ) ) continue;

            $data     = get_plugin_data( $full_path, false, false );
            $slug     = sanitize_key( dirname( $plugin_file ) ?: basename( $plugin_file, '.php' ) );
            $filesize = $this->get_plugin_size( dirname( $full_path ) );
            $php_files = $this->count_php_files( dirname( $full_path ) );
            $hooks    = $this->count_plugin_hooks( $plugin_file );
            $timing   = get_transient( 'rp_timing_' . md5( $plugin_file ) );

            $plugin_data_list[] = [
                'name'      => $data['Name']    ?? $plugin_file,
                'version'   => $data['Version'] ?? '—',
                'file'      => $plugin_file,
                'slug'      => $slug,
                'size_kb'   => $filesize,
                'php_files' => $php_files,
                'hooks'     => $hooks,
                'timing'    => $timing ?: null,
            ];
        }

        // مرتب‌سازی بر اساس hooks (بیشترین اول)
        usort( $plugin_data_list, fn( $a, $b ) => $b['hooks'] - $a['hooks'] );

        $total_plugins = count( $active_plugins );
        $total_size    = array_sum( array_column( $plugin_data_list, 'size_kb' ) );
        $total_hooks   = array_sum( array_column( $plugin_data_list, 'hooks' ) );

        $page_time = round( ( microtime( true ) - $this->page_start_time ) * 1000, 1 );
        $page_mem  = round( ( memory_get_usage() - $this->page_start_mem ) / 1024 / 1024, 2 );

        ?>
        <div class="wrap" dir="rtl" style="font-family: vazirmatn, sans-serif;">
        <h1 style="display:flex;align-items:center;gap:10px;">
            <a href="https://inaser.ir/WP-Performance-Profiler"
               style="text-decoration:none;color:inherit;display:flex;align-items:center;gap:10px;">
                🔍 Wp Performance Profile
                <span style="font-size:13px;color:#888;font-weight:normal;">نسخه ۱.۲.۰</span>
            </a>
        </h1>

            <!-- ── خلاصه وضعیت ── -->
            <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin:20px 0;">
                <?php
                $cards = [
                    [ 'label' => 'پلاگین فعال',      'value' => $total_plugins,          'color' => '#1976d2', 'icon' => '🔌' ],
                    [ 'label' => 'کل hooks ثبت‌شده', 'value' => number_format($total_hooks), 'color' => '#e65100', 'icon' => '🪝' ],
                    [ 'label' => 'حجم کل پلاگین‌ها', 'value' => round($total_size/1024,1).' MB', 'color' => '#2e7d32', 'icon' => '💾' ],
                    [ 'label' => 'حافظه این صفحه',   'value' => $page_mem.' MB',           'color' => '#6a1b9a', 'icon' => '🧠' ],
                ];
                foreach ( $cards as $c ) : ?>
                <div style="background:#fff;border:1px solid #e0e0e0;border-radius:8px;padding:16px;text-align:center;box-shadow:0 1px 3px rgba(0,0,0,.08)">
                    <div style="font-size:28px"><?= $c['icon'] ?></div>
                    <div style="font-size:24px;font-weight:700;color:<?= $c['color'] ?>"><?= $c['value'] ?></div>
                    <div style="font-size:12px;color:#666;margin-top:4px"><?= $c['label'] ?></div>
                </div>
                <?php endforeach; ?>
            </div>

            <?php if ( ! $savequeries_active ) : ?>
            <div style="background:#fff8e1;border-right:4px solid #f57f17;padding:12px 16px;border-radius:4px;margin-bottom:16px;">
                <strong>⚠️ برای نمایش تعداد کوئری‌های هر پلاگین</strong>، این خط را به <code>wp-config.php</code> اضافه کنید:<br>
                <code style="background:#f5f5f5;padding:4px 8px;border-radius:3px;display:inline-block;margin-top:6px;">define( 'SAVEQUERIES', true );</code>
                <br><small style="color:#888">بعد از بررسی، حتماً آن را حذف کنید چون روی سرعت تأثیر می‌گذارد.</small>
            </div>
            <?php endif; ?>

            <!-- ── جدول اصلی ── -->
            <div style="background:#fff;border:1px solid #e0e0e0;border-radius:8px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,.08)">
                <table style="width:100%;border-collapse:collapse;font-size:13px;">
                    <thead>
                        <tr style="background:#f5f5f5;border-bottom:2px solid #e0e0e0;">
                            <th style="padding:12px 16px;text-align:right;font-weight:700;">#</th>
                            <th style="padding:12px 16px;text-align:right;font-weight:700;">نام پلاگین</th>
                            <th style="padding:12px 16px;text-align:center;font-weight:700;">🪝 Hooks</th>
                            <th style="padding:12px 16px;text-align:center;font-weight:700;">📄 فایل PHP</th>
                            <th style="padding:12px 16px;text-align:center;font-weight:700;">💾 حجم</th>
                            <th style="padding:12px 16px;text-align:center;font-weight:700;">ورژن</th>
                            <th style="padding:12px 16px;text-align:center;font-weight:700;">⚠️ ریسک</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $max_hooks = max( array_column( $plugin_data_list, 'hooks' ) ?: [1] );
                        foreach ( $plugin_data_list as $i => $p ) :
                            $risk       = $this->calculate_risk( $p );
                            $risk_color = $risk['color'];
                            $risk_label = $risk['label'];
                            $bar_width  = $max_hooks > 0 ? round( $p['hooks'] / $max_hooks * 100 ) : 0;
                            $row_bg     = $i % 2 === 0 ? '#fff' : '#fafafa';
                        ?>
                        <tr style="background:<?= $row_bg ?>;border-bottom:1px solid #f0f0f0;transition:background .15s"
                            onmouseover="this.style.background='#f3f8ff'"
                            onmouseout="this.style.background='<?= $row_bg ?>'">
                            <td style="padding:10px 16px;color:#aaa;font-size:11px;"><?= $i + 1 ?></td>
                            <td style="padding:10px 16px;">
                                <strong style="display:block;"><?= esc_html( $p['name'] ) ?></strong>
                                <code style="font-size:10px;color:#aaa;"><?= esc_html( $p['file'] ) ?></code>
                            </td>
                            <td style="padding:10px 16px;text-align:center;">
                                <div style="display:flex;align-items:center;gap:6px;justify-content:center;">
                                    <div style="background:#e3f2fd;border-radius:3px;height:6px;width:60px;overflow:hidden;">
                                        <div style="background:#1976d2;height:100%;width:<?= $bar_width ?>%;"></div>
                                    </div>
                                    <strong style="color:#1976d2;"><?= number_format( $p['hooks'] ) ?></strong>
                                </div>
                            </td>
                            <td style="padding:10px 16px;text-align:center;color:#555;"><?= $p['php_files'] ?></td>
                            <td style="padding:10px 16px;text-align:center;color:#555;">
                                <?= $p['size_kb'] >= 1024
                                    ? round( $p['size_kb'] / 1024, 1 ) . ' MB'
                                    : $p['size_kb'] . ' KB' ?>
                            </td>
                            <td style="padding:10px 16px;text-align:center;color:#888;font-size:11px;"><?= esc_html( $p['version'] ) ?></td>
                            <td style="padding:10px 16px;text-align:center;">
                                <span style="background:<?= $risk_color ?>;color:#fff;padding:3px 10px;border-radius:12px;font-size:11px;font-weight:700;">
                                    <?= $risk_label ?>
                                </span>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- ── توضیح ریسک ── -->
            <div style="margin-top:16px;background:#f9f9f9;border:1px solid #e0e0e0;border-radius:6px;padding:14px 18px;">
                <strong>توضیح سطح ریسک:</strong>
                <span style="margin-right:12px;"><span style="background:#c62828;color:#fff;padding:2px 8px;border-radius:10px;font-size:11px;">بالا</span> hooks > 50 یا حجم > 2MB</span>
                <span style="margin-right:12px;"><span style="background:#f57f17;color:#fff;padding:2px 8px;border-radius:10px;font-size:11px;">متوسط</span> hooks بین ۲۰-۵۰</span>
                <span><span style="background:#2e7d32;color:#fff;padding:2px 8px;border-radius:10px;font-size:11px;">پایین</span> hooks < 20</span>
            </div>

            <!-- ── راهنما ── -->
            <div style="margin-top:20px;background:#e8f5e9;border-right:4px solid #2e7d32;padding:14px 18px;border-radius:4px;">
                <strong>📋 چطور استفاده کنم؟</strong><br>
                <ol style="margin:8px 0 0;padding-right:20px;line-height:2">
                    <li>پلاگین‌هایی که <strong>Hooks بالا</strong> دارند مظنون اصلی هستند.</li>
                    <li>برای تأیید: پلاگین پرهوک را غیرفعال کنید و سرعت را با Query Monitor بسنجید.</li>
                    <li>داده‌های این صفحه هر بار لود می‌شود — نیازی به cache نیست.</li>
                </ol>
            </div>

     <p style="margin-top:20px;color:#aaa;font-size:11px;text-align:center;line-height:1.7;">
    Wp Performance Profiler v1.2.0 — ابزار تحلیل عملکرد پلاگین‌ها مخصوص مدیران سئو <br>
    این افزونه فقط در محیط مدیریت اجرا می‌شود و هیچ تأثیری بر سرعت یا تجربه کاربران سایت ندارد.<br><br>

    برای گزارش خطا، پیشنهاد یا دریافت پشتیبانی:
</p>

<div style="text-align:center;margin-top:10px;">
    <a href="mailto:nasershasavar@gmail.com"
       style="display:inline-block;margin:4px 6px;padding:5px 10px;border:1px solid #444;border-radius:6px;
       color:#aaa;text-decoration:none;font-size:11px;">
       Email
    </a>

    <a href="https://t.me/nasertel"
       style="display:inline-block;margin:4px 6px;padding:5px 10px;border:1px solid #444;border-radius:6px;
       color:#aaa;text-decoration:none;font-size:11px;">
       Telegram
    </a>

    <a href="https://inaser.ir"
       style="display:inline-block;margin:4px 6px;padding:5px 10px;border:1px solid #444;border-radius:6px;
       color:#aaa;text-decoration:none;font-size:11px;">
       Website
    </a>

    <a href="https://inaser.ir/WP-Performance-Profiler"
       style="display:inline-block;margin:4px 6px;padding:5px 10px;border:1px solid #444;border-radius:6px;
       color:#aaa;text-decoration:none;font-size:11px;">
       Docs
    </a>

    <a href="https://inaser.ir/fa/WP-Performance-Profiler"
       style="display:inline-block;margin:4px 6px;padding:5px 10px;border:1px solid #444;border-radius:6px;
       color:#aaa;text-decoration:none;font-size:11px;">
       Help (FA)
    </a>
</div>
        </div>
        <?php
    }

    /* ──────────────────────────────────────────
       شمارش hooks یک پلاگین
    ────────────────────────────────────────── */
    private function count_plugin_hooks( string $plugin_file ): int {
        global $wp_filter;

        $slug  = sanitize_key( dirname( $plugin_file ) ?: basename( $plugin_file, '.php' ) );
        $count = 0;

        foreach ( $wp_filter as $hook_name => $hook_obj ) {
            if ( ! is_a( $hook_obj, 'WP_Hook' ) ) continue;
            foreach ( $hook_obj->callbacks as $priority => $callbacks ) {
                foreach ( $callbacks as $callback ) {
                    $fn = $callback['function'];
                    $file = '';

                    try {
                        if ( is_string( $fn ) && function_exists( $fn ) ) {
                            $ref  = new ReflectionFunction( $fn );
                            $file = $ref->getFileName();
                        } elseif ( is_array( $fn ) && count( $fn ) === 2 ) {
                            $ref  = new ReflectionMethod( $fn[0], $fn[1] );
                            $file = $ref->getFileName();
                        } elseif ( $fn instanceof Closure ) {
                            $ref  = new ReflectionFunction( $fn );
                            $file = $ref->getFileName();
                        }
                    } catch ( ReflectionException $e ) {
                        continue;
                    }

                    if ( $file && strpos( $file, WP_PLUGIN_DIR . '/' . dirname( $plugin_file ) ) === 0 ) {
                        $count++;
                    }
                }
            }
        }

        return $count;
    }

    /* ──────────────────────────────────────────
       حجم کل پوشه پلاگین (KB)
    ────────────────────────────────────────── */
    private function get_plugin_size( string $dir ): int {
        if ( ! is_dir( $dir ) ) return 0;
        $size = 0;
        foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
            if ( $file->isFile() ) {
                $size += $file->getSize();
            }
        }
        return (int) round( $size / 1024 );
    }

    /* ──────────────────────────────────────────
       تعداد فایل‌های PHP
    ────────────────────────────────────────── */
    private function count_php_files( string $dir ): int {
        if ( ! is_dir( $dir ) ) return 1;
        $count = 0;
        foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
            if ( $file->isFile() && $file->getExtension() === 'php' ) {
                $count++;
            }
        }
        return $count;
    }

    /* ──────────────────────────────────────────
       محاسبه سطح ریسک
    ────────────────────────────────────────── */
    private function calculate_risk( array $p ): array {
        $hooks   = $p['hooks'];
        $size_kb = $p['size_kb'];

        if ( $hooks > 50 || $size_kb > 2048 ) {
            return [ 'label' => 'بالا', 'color' => '#c62828' ];
        }
        if ( $hooks > 20 || $size_kb > 512 ) {
            return [ 'label' => 'متوسط', 'color' => '#f57f17' ];
        }
        return [ 'label' => 'پایین', 'color' => '#2e7d32' ];
    }
}
