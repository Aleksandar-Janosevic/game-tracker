@once
    @push('scripts')
        <script>
            // Chart.js itself and its theme defaults are bundled in resources/js/app.js.
            window.fmtHours = (h) => { h = Number(h || 0); return (h >= 10 ? Math.round(h) : h.toFixed(1)) + 'h'; };

            // Restrained categorical palette for per-game series (readable on zinc-900, green leads).
            window.GAME_PALETTE = ['#10b981', '#38bdf8', '#a78bfa', '#fb7185', '#fbbf24', '#f472b6', '#22d3ee', '#fb923c'];
            window.OTHER_COLOR = '#52525b';
            window.gameColors = {};
            window.setGameColors = (ids) => { window.gameColors = {}; [...ids].sort((a, b) => a - b).forEach((id, i) => window.gameColors[id] = GAME_PALETTE[i % GAME_PALETTE.length]); };
            window.fmtDur = (hours) => { const s = Math.round(Number(hours || 0) * 3600); if (s <= 0) return '0m'; if (s < 60) return '<1m'; const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60); return h > 0 ? `${h}h ${m}m` : `${m}m`; };

            // Grouped bars: each day/week shows its games side by side, tallest first, one colour per game.
            // Dataset k holds the k-th tallest game of every bucket, so bars descend within each group.
            // Buckets with more games than `maxBars` fold the smallest ones into a grey "Other" bar.
            window.groupedChart = (canvas, series, maxBars = 6) => {
                const old = canvas.parentElement.nextElementSibling;
                if (old && old.classList.contains('chart-legend')) old.remove();

                const rows = series.points.map(p => {
                    const sorted = [...p.by_game].sort((a, b) => b.seconds - a.seconds);
                    const titles = Object.fromEntries((series.games || []).map(g => [g.game_id, g.title]));
                    let bars = sorted.map(b => ({ title: titles[b.game_id] || 'Unknown', seconds: b.seconds, color: gameColors[b.game_id] || GAME_PALETTE[0] }));
                    if (bars.length > maxBars) {
                        const rest = bars.slice(maxBars - 1);
                        bars = [...bars.slice(0, maxBars - 1), { title: `Other (${rest.length} games)`, seconds: rest.reduce((a, b) => a + b.seconds, 0), color: OTHER_COLOR }];
                    }
                    return { total: p.seconds, bars };
                });
                const slots = Math.max(1, ...rows.map(r => r.bars.length));
                const datasets = Array.from({ length: slots }, (_, k) => ({
                    data: rows.map(r => (r.bars[k] ? r.bars[k].seconds / 3600 : null)),
                    backgroundColor: rows.map(r => (r.bars[k] ? r.bars[k].color : 'transparent')),
                    bars: rows.map(r => r.bars[k] || null),
                    borderWidth: 1, borderColor: '#18181b', borderRadius: 2, skipNull: true, maxBarThickness: 120, categoryPercentage: 1, barPercentage: 1,
                }));

                const todayIdx = series.points.findIndex(p => p.bucket === series.today_bucket);
                const todayBand = {
                    id: 'todayBand',
                    beforeDatasetsDraw(chart) {
                        if (todayIdx < 0) return;
                        const { ctx, chartArea, scales: { x } } = chart;
                        const w = x.width / series.points.length;
                        ctx.save(); ctx.fillStyle = 'rgba(255,255,255,0.04)';
                        ctx.fillRect(x.getPixelForValue(todayIdx) - w / 2, chartArea.top, w, chartArea.bottom - chartArea.top);
                        ctx.restore();
                    },
                };

                const chart = new Chart(canvas, {
                    type: 'bar',
                    data: { labels: series.points.map(p => p.label), datasets },
                    plugins: [todayBand],
                    options: {
                        responsive: true, maintainAspectRatio: false,
                        interaction: { mode: 'nearest', intersect: true },
                        plugins: {
                            legend: { display: false },
                            tooltip: {
                                displayColors: true, boxWidth: 8, boxHeight: 8,
                                filter: (item) => item.parsed.y !== null && item.parsed.y > 0,
                                callbacks: {
                                    title: (items) => (items[0] ? items[0].label + (items[0].dataIndex === todayIdx ? ' (today)' : '') : ''),
                                    label: (c) => {
                                        const bar = c.dataset.bars[c.dataIndex];
                                        if (!bar) return '';
                                        const pct = rows[c.dataIndex].total > 0 ? Math.round(bar.seconds / rows[c.dataIndex].total * 100) : 0;
                                        return ` ${bar.title}: ${fmtDur(bar.seconds / 3600)} (${pct}%)`;
                                    },
                                    labelColor: (c) => { const bar = c.dataset.bars[c.dataIndex]; return { borderColor: 'transparent', backgroundColor: bar ? bar.color : 'transparent' }; },
                                    footer: (items) => (items[0] ? `${series.granularity === 'week' ? 'Week' : 'Day'} total: ${fmtDur(rows[items[0].dataIndex].total / 3600)}` : ''),
                                },
                            },
                        },
                        scales: {
                            x: { grid: { display: false }, border: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 12, color: (c) => (c.index === todayIdx ? '#10b981' : '#71717a') } },
                            y: { grid: { color: '#27272a' }, border: { display: false }, beginAtZero: true, ticks: { callback: (v) => v + 'h' } },
                        },
                    },
                });

                // Legend: every game in the range with its total time and share of the range.
                const total = (series.games || []).reduce((a, g) => a + g.seconds, 0);
                const legend = document.createElement('div');
                legend.className = 'chart-legend mt-4 flex flex-wrap gap-x-6 gap-y-2 text-xs text-zinc-400';
                (series.games || []).forEach(g => {
                    const pct = total > 0 ? Math.round(g.seconds / total * 100) : 0;
                    const item = document.createElement('div');
                    item.className = 'flex min-w-0 items-center gap-2';
                    const dot = document.createElement('span');
                    dot.className = 'size-2 shrink-0 rounded-sm'; dot.style.background = gameColors[g.game_id] || GAME_PALETTE[0];
                    const name = document.createElement('span');
                    name.className = 'max-w-48 truncate text-zinc-300'; name.textContent = g.title;
                    const figures = document.createElement('span');
                    figures.className = 'tabular-nums text-zinc-500'; figures.textContent = `${fmtDur(g.seconds / 3600)} · ${pct}%`;
                    item.append(dot, name, figures); legend.append(item);
                });
                canvas.parentElement.insertAdjacentElement('afterend', legend);
                return chart;
            };
            window.barChart = (canvas, labels, values, opts = {}) => new Chart(canvas, {
                type: 'bar',
                data: { labels, datasets: [{ data: values, backgroundColor: '#10b981', borderWidth: 0, borderRadius: 2, maxBarThickness: 32 }] },
                options: {
                    indexAxis: opts.horizontal ? 'y' : 'x',
                    responsive: true, maintainAspectRatio: false,
                    plugins: { tooltip: { callbacks: { label: (c) => ' ' + fmtHours(c.parsed[opts.horizontal ? 'x' : 'y']) } } },
                    scales: {
                        x: { type: opts.horizontal ? 'linear' : 'category', grid: { color: '#27272a', display: !!opts.horizontal }, border: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: opts.horizontal ? 6 : 12 } },
                        y: { type: opts.horizontal ? 'category' : 'linear', grid: { color: '#27272a', display: !opts.horizontal }, border: { display: false }, beginAtZero: true, ticks: { callback: opts.horizontal ? undefined : (v) => v + 'h' } },
                    },
                },
            });

            // A game's playtime trend card (game page and the library's inline panel).
            document.addEventListener('alpine:init', () => {
                Alpine.data('gameTrend', (url, gameId, initial, range) => { let chart; return ({
                    url, gameId, range,
                    init() { setGameColors([gameId]); chart = groupedChart(this.$refs.canvas, initial); },
                    destroy() { chart && chart.destroy(); },
                    async setRange(r) {
                        this.range = r;
                        const res = await fetch(`${this.url}?range=${r}&game_id=${this.gameId}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                        if (!res.ok) return;
                        const d = await res.json();
                        chart.destroy();
                        chart = groupedChart(this.$refs.canvas, d);
                    },
                }); });
            });
        </script>
    @endpush
@endonce
