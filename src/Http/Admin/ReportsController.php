<?php

declare(strict_types=1);

namespace VpnGw\Http\Admin;

use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Stream;
use VpnGw\Admin\ActivityReport;
use VpnGw\Admin\LogReader;
use VpnGw\Admin\ReportExport;
use VpnGw\Config;
use VpnGw\Http\Session;
use VpnGw\Http\View;
use VpnGw\Log\AuditLogger;

/**
 * «Журнали» → «Звіти»: activity for a period — successful accesses and failed attempts per
 * user, top addresses, failure types, per day — and the same as an Excel workbook.
 */
final class ReportsController extends AdminController
{
    /** The longest period, days. */
    public const MAX_DAYS = 366;

    public function __construct(
        Config $cfg,
        Session $session,
        View $view,
        ClockInterface $clock,
        AuditLogger $audit,
        private readonly LogReader $reader,
    ) {
        parent::__construct($cfg, $session, $view, $clock, $audit);
    }

    public function show(Request $request, Response $response): Response
    {
        return $this->guarded($request, $response, function () use ($request, $response): Response {
            [$from, $to, $preset, $notice] = $this->period($this->query($request));
            $report = ActivityReport::build($this->reader, $from, $to, $this->clock->now()->format('Y-m-d H:i:s'));
            return $this->page($response, 'admin_reports', 'reports', [
                'report' => $report,
                'preset' => $preset,
                'presets' => $this->presets(),
                'notice' => $notice,
                'gaps' => $this->gaps(),
            ]);
        });
    }

    public function xlsx(Request $request, Response $response): Response
    {
        return $this->guarded($request, $response, function (string $admin) use ($request, $response): Response {
            [$from, $to] = $this->period($this->query($request));
            $report = ActivityReport::build($this->reader, $from, $to, $this->clock->now()->format('Y-m-d H:i:s'));
            $bytes = ReportExport::xlsx($report);
            $name = 'VPN-GW_report_' . $from . ($from === $to ? '' : '_' . $to) . '.xlsx';
            $this->audit->event('admin_report_export', $admin, $this->remote($request), ['from' => $from, 'to' => $to]);
            $fh = fopen('php://temp', 'w+b');
            if ($fh === false) {
                return $response->withStatus(500);
            }
            fwrite($fh, $bytes);
            rewind($fh);
            return $response
                ->withBody(new Stream($fh))
                ->withHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
                ->withHeader('Content-Disposition', "attachment; filename=\"VPN-GW_report_{$from}_{$to}.xlsx\"; filename*=UTF-8''" . rawurlencode($name))
                ->withHeader('Content-Length', (string) strlen($bytes))
                ->withHeader('X-Content-Type-Options', 'nosniff');
        });
    }

    /**
     * from / to (Y-m-d) from the query: a preset or two dates; default — the past 7 days.
     *
     * @param array<string, string> $q
     * @return array{0: string, 1: string, 2: string, 3: ?string} from, to, preset, notice
     */
    private function period(array $q): array
    {
        $presets = $this->presets();
        $preset = $q['preset'] ?? '';
        if (isset($presets[$preset])) {
            return [$presets[$preset][1], $presets[$preset][2], $preset, null];
        }
        $from = self::date($q['from'] ?? '');
        $to = self::date($q['to'] ?? '');
        if ($from === null || $to === null) {
            return [$presets['7d'][1], $presets['7d'][2], ($q['from'] ?? '') === '' ? '7d' : '', ($q['from'] ?? '') === '' ? null : 'Неправильна дата — показано останні 7 днів.'];
        }
        $notice = null;
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $days = (int) ((strtotime($to) - strtotime($from)) / 86400) + 1;
        if ($days > self::MAX_DAYS) {
            $from = date('Y-m-d', (int) strtotime($to . ' -' . (self::MAX_DAYS - 1) . ' days'));
            $notice = 'Період обмежено ' . self::MAX_DAYS . ' днями.';
        }
        return [$from, $to, '', $notice];
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> key => [label, from, to] */
    private function presets(): array
    {
        $today = $this->clock->now()->setTime(0, 0);
        $d = static fn (\DateTimeImmutable $x): string => $x->format('Y-m-d');
        $firstThis = $today->modify('first day of this month');
        return [
            'today' => ['Сьогодні', $d($today), $d($today)],
            'yesterday' => ['Вчора', $d($today->modify('-1 day')), $d($today->modify('-1 day'))],
            '7d' => ['7 днів', $d($today->modify('-6 day')), $d($today)],
            '30d' => ['30 днів', $d($today->modify('-29 day')), $d($today)],
            'month' => ['Цей місяць', $d($firstThis), $d($today)],
            'prev_month' => ['Минулий місяць', $d($firstThis->modify('-1 month')), $d($firstThis->modify('-1 day'))],
        ];
    }

    /** @return list<string> why counts may be incomplete */
    private function gaps(): array
    {
        $out = [];
        $cats = array_map('trim', explode(',', $this->cfg->get('LOG_EVENTS')));
        if (!in_array('auth', $cats, true)) {
            $out[] = 'У «Налаштування журналів» не записуються події входу (категорія «Вхід користувачів») — входів і невдалих спроб у звіті не буде.';
        }
        if (!in_array('enroll', $cats, true)) {
            $out[] = 'Не записуються події реєстрації автентифікаторів — їх немає у звіті.';
        }
        if ($this->cfg->get('LOG_LEVEL') === 'warning') {
            $out[] = 'Рівень журналу «Лише невдачі та помилки» — успішні входи не записуються, у звіті їх 0.';
        }
        return $out;
    }

    private static function date(string $v): ?string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return $d !== false && $d->format('Y-m-d') === $v ? $v : null;
    }
}
