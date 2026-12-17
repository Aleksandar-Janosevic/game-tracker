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
            window.barChart = (canvas, labels, values, opts = {}) => new Chart(canvas, {
                type: 'bar',
                data: { labels, datasets: [{ data: values, backgroundColor: '#f59e0b', borderWidth: 0, borderRadius: 2, maxBarThickness: 32 }] },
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
