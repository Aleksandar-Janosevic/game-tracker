@once
    @push('head')
        <script src="https://cdn.jsdelivr.net/npm/chart.js@4"></script>
    @endpush
    @push('scripts')
        <script>
            if (window.Chart) {
                Chart.defaults.font.family = "'Inter', ui-sans-serif, system-ui, sans-serif";
                Chart.defaults.font.size = 12;
                Chart.defaults.color = '#71717a';
                Chart.defaults.borderColor = '#27272a';
                Chart.defaults.animation = false;
                Chart.defaults.plugins.legend.display = false;
                Object.assign(Chart.defaults.plugins.tooltip, {
                    backgroundColor: '#18181b', borderColor: '#27272a', borderWidth: 1,
                    titleColor: '#fafafa', bodyColor: '#d4d4d8', padding: 12, cornerRadius: 6, displayColors: false,
                });
            }
            window.fmtHours = (h) => { h = Number(h || 0); return (h >= 10 ? Math.round(h) : h.toFixed(1)) + 'h'; };

            // Restrained categorical palette for per-game series (readable on zinc-900, green leads).
            window.GAME_PALETTE = ['#10b981', '#38bdf8', '#a78bfa', '#fb7185', '#fbbf24', '#f472b6', '#22d3ee', '#fb923c'];
            window.OTHER_COLOR = '#52525b';
            window.gameColors = {};
            window.setGameColors = (ids) => { window.gameColors = {}; [...ids].sort((a, b) => a - b).forEach((id, i) => window.gameColors[id] = GAME_PALETTE[i % GAME_PALETTE.length]); };
            window.fmtDur = (hours) => { const s = Math.round(Number(hours || 0) * 3600); if (s <= 0) return '0m'; if (s < 60) return '<1m'; const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60); return h > 0 ? `${h}h ${m}m` : `${m}m`; };

            // Stacked bars, one colour per game. Games beyond the top 7 are folded into "Other".
            window.stackedChart = (canvas, series, maxGames = 7) => {
                const games = series.games || [];
                const shown = games.slice(0, maxGames);
                const shownIds = new Set(shown.map(g => g.game_id));
                const datasets = shown.map(g => ({
                    label: g.title,
                    data: series.points.map(p => (p.by_game.find(b => b.game_id === g.game_id) || { seconds: 0 }).seconds / 3600),
                    backgroundColor: window.gameColors[g.game_id] || GAME_PALETTE[0],
                }));
                if (games.length > maxGames) {
                    datasets.push({
                        label: 'Other', backgroundColor: OTHER_COLOR,
                        data: series.points.map(p => p.by_game.filter(b => !shownIds.has(b.game_id)).reduce((a, b) => a + b.seconds / 3600, 0)),
                    });
                }
                datasets.forEach(d => Object.assign(d, { borderColor: '#18181b', borderWidth: 1, borderRadius: 0, maxBarThickness: 32 }));
                return new Chart(canvas, {
                    type: 'bar',
                    data: { labels: series.points.map(p => p.label), datasets },
                    options: {
                        responsive: true, maintainAspectRatio: false,
                        interaction: { mode: 'index', intersect: false },
                        plugins: {
                            legend: { display: true, position: 'bottom', labels: { color: '#a1a1aa', boxWidth: 10, boxHeight: 10, padding: 16,
                                generateLabels: (chart) => Chart.defaults.plugins.legend.labels.generateLabels(chart).map(l => ({ ...l, text: l.text.length > 28 ? l.text.slice(0, 27) + '…' : l.text })) } },
                            tooltip: {
                                displayColors: true, boxWidth: 8, boxHeight: 8, usePointStyle: false,
                                itemSort: (a, b) => b.parsed.y - a.parsed.y,
                                filter: (item) => item.parsed.y > 0,
                                callbacks: {
                                    label: (c) => ` ${c.dataset.label}: ${fmtDur(c.parsed.y)}`,
                                    footer: (items) => items.length > 1 ? `Total: ${fmtDur(items.reduce((a, i) => a + i.parsed.y, 0))}` : '',
                                },
                                footerColor: '#fafafa',
                            },
                        },
                        scales: {
                            x: { stacked: true, grid: { display: false }, border: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 12 } },
                            y: { stacked: true, grid: { color: '#27272a' }, border: { display: false }, beginAtZero: true, ticks: { callback: (v) => v + 'h' } },
                        },
                    },
                });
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
        </script>
    @endpush
@endonce
