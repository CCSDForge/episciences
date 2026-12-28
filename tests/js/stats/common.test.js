/**
 * Charts of the statistics page: Chart.js 4 configuration and table view
 */

const path = require('path');

const {
    STAT_COLORS,
    STAT_DEFAULT_COLOR,
    STAT_OUTLINES,
    statSeriesColor,
    statHorizontalChartHeight,
    statGroupWidth,
    statChartMaxWidth,
    buildBarChartConfig,
    buildChartTable,
    buildChartCsvRows,
    createBarChart,
    statArticlesText,
} = require(path.join(__dirname, '../../../public/js/stats/common.js'));

function datasets() {
    return [
        { label: 'Submissions', data: [3, 27, 29] },
        { label: 'Accepted', data: [0, 11, 13] },
    ];
}

const STATUS_COLOURS = {
    '--paper-status-4': '#99dd00',
    '--paper-status-5': '#fe1b00',
    '--paper-status-16': '#009527',
};

// the variables given by the stylesheet
function setStatusColours() {
    Object.entries(STATUS_COLOURS).forEach(([name, colour]) =>
        document.documentElement.style.setProperty(name, colour)
    );
}

function unsetStatusColours() {
    Object.keys(STATUS_COLOURS).forEach(name =>
        document.documentElement.style.removeProperty(name)
    );
}

describe('buildBarChartConfig', function () {
    beforeEach(setStatusColours);
    afterEach(unsetStatusColours);

    afterEach(function () {
        delete global.ChartDataLabels;
    });

    it('builds a vertical bar chart with Chart.js 4 options', function () {
        const config = buildBarChartConfig(
            ['2022', '2023', '2024'],
            datasets()
        );

        expect(config.type).toBe('bar');
        expect(config.options.indexAxis).toBeUndefined();
        expect(config.options.scales.y.beginAtZero).toBe(true);
        expect(config.options.scales.y.ticks.precision).toBe(0);
        expect(config.options.scales.x.grid.display).toBe(false);
        expect(config.options.maintainAspectRatio).toBe(false);
        expect(config.options.interaction).toEqual({
            mode: 'index',
            intersect: false,
        });
        expect(config.options.plugins.legend.display).toBe(true);
        // no value on every bar
        expect(config.options.plugins.datalabels.display).toBe(false);
        expect(config.plugins).toEqual([]);
    });

    it('colours the series by their key, whatever their position', function () {
        const colours = datasets =>
            buildBarChartConfig(['2022'], datasets).data.datasets.map(
                d => d.backgroundColor
            );
        const refused = { key: 'refused', label: 'a', data: [1] };
        const accepted = { key: 'accepted', label: 'b', data: [2] };

        expect(colours([refused, accepted])).toEqual(['#fe1b00', '#99dd00']);
        expect(colours([accepted])).toEqual(['#99dd00']);
        expect(colours([{ label: 'Users', data: [3] }])).toEqual([
            STAT_DEFAULT_COLOR,
        ]);
    });

    it('never gives the same colour to two series of a chart, nor to a delay and a status', function () {
        const colours = keys => keys.map(key => statSeriesColor(key));
        const indicators = colours([
            'submitted',
            'accepted',
            'refused',
            'published',
            'acceptanceDelay',
            'publicationDelay',
        ]);
        const repositories = colours([
            ...[1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11].map(i => 'repository' + i),
            'others',
        ]);

        expect(new Set(indicators).size).toBe(6);
        expect(new Set(repositories).size).toBe(12);
    });

    it('outlines the accepted papers only', function () {
        const [accepted, published] = buildBarChartConfig(
            ['2022'],
            [
                { key: 'accepted', label: 'a', data: [1] },
                { key: 'published', label: 'b', data: [2] },
            ]
        ).data.datasets;

        expect(accepted.borderColor).toBe(STAT_OUTLINES.accepted);
        expect(accepted.borderWidth).toBe(1);
        expect(published.borderColor).toBeUndefined();
    });

    it('keeps a visible colour without the stylesheet', function () {
        unsetStatusColours();

        expect(statSeriesColor('accepted')).toBe(STAT_DEFAULT_COLOR);
    });

    it('does not change the data nor the given datasets', function () {
        const given = datasets();
        const config = buildBarChartConfig(['2022', '2023', '2024'], given);

        expect(config.data.datasets[0].data).toEqual([3, 27, 29]);
        expect(given[0].backgroundColor).toBeUndefined();
    });

    it('keeps the bars of a group side by side', function () {
        expect(statGroupWidth(1)).toBe(0.6);
        expect(statGroupWidth(2)).toBeCloseTo(0.36);
        expect(statGroupWidth(4)).toBeCloseTo(0.68);
        expect(statGroupWidth(8)).toBe(0.8);
        expect(
            buildBarChartConfig(['2022'], datasets()).options.datasets.bar
                .categoryPercentage
        ).toBeCloseTo(0.36);
    });

    it('builds horizontal bars with the values at their end', function () {
        global.ChartDataLabels = { id: 'datalabels' };

        const config = buildBarChartConfig(
            ['Member', 'Reviewer'],
            [{ label: 'Users', data: [203, 88] }],
            { horizontal: true, valueLabels: true, legend: false }
        );

        expect(config.options.indexAxis).toBe('y');
        expect(config.options.scales.x.beginAtZero).toBe(true);
        expect(config.options.scales.y.grid.display).toBe(false);
        expect(config.options.plugins.legend.display).toBe(false);
        expect(config.plugins).toEqual([global.ChartDataLabels]);
        expect(config.options.plugins.datalabels.display).toBe(true);
        expect(config.options.plugins.datalabels.anchor).toBe('end');
    });

    it('keeps the values above the bars out of the legend', function () {
        global.ChartDataLabels = { id: 'datalabels' };

        const { scales, layout } = buildBarChartConfig(['2025'], datasets(), {
            valueLabels: true,
        }).options;

        expect(scales.y.grace).toBe('10%');
        expect(scales.x.grace).toBeUndefined();
        expect(layout).toBeUndefined();
    });

    it('keeps room at the end of the horizontal bars for their values', function () {
        global.ChartDataLabels = { id: 'datalabels' };

        const { scales, layout } = buildBarChartConfig(['Member'], datasets(), {
            horizontal: true,
            valueLabels: true,
        }).options;

        expect(layout).toEqual({ padding: { right: 32 } });
        expect(scales.x.grace).toBeUndefined();
        expect(scales.y.grace).toBeUndefined();
    });

    it('does not extend the axis of a chart without value labels', function () {
        const { scales } = buildBarChartConfig(['2025'], datasets()).options;

        expect(scales.y.grace).toBeUndefined();
    });

    it('formats the values above the bars, a value of 0 included', function () {
        global.ChartDataLabels = { id: 'datalabels' };

        const { formatter } = buildBarChartConfig(
            ['2024'],
            [
                { label: 'Acceptance', data: [0] },
                { label: 'Publication', data: [null] },
            ],
            { valueLabels: true, format: value => value + ' jours' }
        ).options.plugins.datalabels;

        expect(formatter(0)).toBe('0 jours');
        expect(formatter(null)).toBeNull();
    });
});

describe('statChartMaxWidth', function () {
    it('does not widen the chart of a single year', function () {
        // one year, four series: about 48px by bar
        expect(statChartMaxWidth(1, 4)).toBe(332);
        expect(statChartMaxWidth(1, 1)).toBe(320);
        // five years: wider than the panel, the chart takes the whole width
        expect(statChartMaxWidth(5, 4)).toBeGreaterThan(1200);
    });
});

describe('stacked bars', function () {
    it('stacks the series in one bar by category, with the total in the tooltip', function () {
        const config = buildBarChartConfig(['2023', '2024'], datasets(), {
            stacked: true,
        });

        expect(config.options.scales.x.stacked).toBe(true);
        expect(config.options.scales.y.stacked).toBe(true);
        expect(config.options.datasets.bar.categoryPercentage).toBe(
            statGroupWidth(1)
        );
        expect(config.data.datasets[0].borderWidth).toEqual({ top: 2 });
        expect(config.data.datasets[0].borderColor).toBe('#fff');
        expect(
            config.options.plugins.tooltip.callbacks.footer([
                { parsed: { y: 27 } },
                { parsed: { y: 3 } },
            ])
        ).toBe('Total : 30');
    });

    it('does not stack by default', function () {
        const config = buildBarChartConfig(['2023'], datasets());

        expect(config.options.scales.y.stacked).toBeUndefined();
        expect(config.options.plugins.tooltip.callbacks).toBeUndefined();
    });
});

describe('buildChartCsvRows', function () {
    it('gives a header and a row by category, with the raw values', function () {
        expect(
            buildChartCsvRows(
                'Year',
                ['2023', '2024'],
                [
                    { label: 'Acceptance', data: [57, null] },
                    { label: 'Publication', data: [234, 277] },
                ]
            )
        ).toEqual([
            ['Year', 'Acceptance', 'Publication'],
            ['2023', 57, 234],
            ['2024', '', 277],
        ]);
    });

    it('ends with the rows given apart', function () {
        expect(
            buildChartCsvRows(
                'Role',
                ['Member', 'Author'],
                [{ label: 'Users', data: [203, 81] }],
                [['Total number of users', 230]]
            )
        ).toEqual([
            ['Role', 'Users'],
            ['Member', 203],
            ['Author', 81],
            ['Total number of users', 230],
        ]);
    });
});

describe('buildChartTable', function () {
    it('lists the values of each series by category', function () {
        const details = buildChartTable(
            'Submissions by year',
            ['2022', '2023'],
            [
                { label: 'Submissions', data: [3, 27] },
                { label: 'Delay', data: [null, 57] },
            ]
        );

        expect(details.tagName).toBe('DETAILS');
        expect(details.querySelector('summary').textContent).toBe(
            'Voir les données'
        );
        expect(details.querySelector('caption').textContent).toBe(
            'Submissions by year'
        );
        expect(
            Array.from(details.querySelectorAll('thead th')).map(
                th => th.textContent
            )
        ).toEqual(['', 'Submissions', 'Delay']);

        const rows = Array.from(details.querySelectorAll('tbody tr')).map(tr =>
            Array.from(tr.children).map(cell => cell.textContent)
        );
        expect(rows).toEqual([
            ['2022', '3', '–'],
            ['2023', '27', '57'],
        ]);
    });

    it('formats the values', function () {
        const details = buildChartTable(
            '',
            ['2023'],
            [{ label: 'Delay', data: [57] }],
            value => value + ' days'
        );

        expect(details.querySelector('tbody td').textContent).toBe('57 days');
    });

    it('inserts the labels as text', function () {
        const details = buildChartTable(
            '',
            ['<img src=x onerror=alert(1)>'],
            [{ label: '<b>HAL</b>', data: [1] }]
        );

        expect(details.querySelector('img')).toBeNull();
        expect(details.querySelector('b')).toBeNull();
        expect(details.querySelector('tbody th').textContent).toBe(
            '<img src=x onerror=alert(1)>'
        );
    });
});

describe('createBarChart', function () {
    beforeEach(function () {
        document.body.innerHTML = `
            <canvas id="by-year" aria-label="Submissions by year"></canvas>
            <div class="stat-chart-data" data-chart="by-year"></div>
        `;
    });

    afterEach(function () {
        delete global.Chart;
    });

    it('draws the chart and its table view', function () {
        global.Chart = jest.fn(function (canvas, config) {
            this.canvas = canvas;
            this.config = config;
        });

        const chart = createBarChart(
            'by-year',
            ['2022', '2023', '2024'],
            datasets()
        );

        expect(global.Chart).toHaveBeenCalledTimes(1);
        expect(chart.canvas.id).toBe('by-year');
        expect(chart.config.type).toBe('bar');
        expect(
            document.querySelectorAll('.stat-chart-data tbody tr')
        ).toHaveLength(3);
        // several years: the whole width
        expect(chart.canvas.parentElement.style.maxWidth).toBe('');
    });

    it('narrows the chart of a single year', function () {
        global.Chart = jest.fn();
        document.body.innerHTML = `
            <div class="stat-chart"><canvas id="one-year"></canvas></div>
        `;

        createBarChart('one-year', ['2026'], datasets());

        expect(document.querySelector('.stat-chart').style.maxWidth).toBe(
            statChartMaxWidth(1, 2) + 'px'
        );
    });

    it('draws the grouped series, the table keeps them all', function () {
        global.Chart = jest.fn();

        createBarChart('by-year', ['2022', '2023', '2024'], datasets(), {
            chartDatasets: [
                { key: 'others', label: 'Others', data: [3, 38, 42] },
            ],
        });

        expect(
            global.Chart.mock.calls[0][1].data.datasets.map(d => d.label)
        ).toEqual(['Others']);
        expect(
            document.querySelectorAll('.stat-chart-data thead th')
        ).toHaveLength(3);
    });

    it('gives every horizontal bar its room', function () {
        global.Chart = jest.fn();
        document.body.innerHTML =
            '<div class="stat-chart"><canvas id="repos"></canvas></div>';
        const labels = Array.from({ length: 20 }, (_, i) => 'repo' + i);

        createBarChart(
            'repos',
            labels,
            [{ label: 'a', data: labels.map(() => 1) }],
            {
                horizontal: true,
                fitHeight: true,
            }
        );

        expect(document.querySelector('.stat-chart').style.height).toBe(
            '660px'
        );
        expect(statHorizontalChartHeight(1)).toBe(160);
    });

    it('draws some of the categories only, the table keeps them all', function () {
        global.Chart = jest.fn();

        createBarChart(
            'by-year',
            ['HAL', 'arXiv'],
            [{ label: 'a', data: [4, 0] }],
            {
                horizontal: true,
                chartLabels: ['HAL'],
                chartDatasets: [{ label: 'a', data: [4] }],
            }
        );

        expect(global.Chart.mock.calls[0][1].data.labels).toEqual(['HAL']);
        expect(
            document.querySelectorAll('.stat-chart-data tbody tr')
        ).toHaveLength(2);
    });

    it('does nothing without canvas or data', function () {
        global.Chart = jest.fn();

        expect(createBarChart('missing', ['2022'], datasets())).toBeNull();
        expect(createBarChart('by-year', ['2022'], [])).toBeNull();
        expect(global.Chart).not.toHaveBeenCalled();
    });

    it('adds the CSV export of the chart under its table', function () {
        const csv = require(
            path.join(__dirname, '../../../public/js/stats/csv.js')
        );
        Object.assign(global, csv);
        global.Chart = jest.fn();

        createBarChart('by-year', ['2022', '2023', '2024'], datasets(), {
            categoryLabel: 'Year',
        });

        expect(
            document.querySelector('.stat-chart-data .stat-csv-button')
        ).not.toBeNull();

        Object.keys(csv).forEach(key => delete global[key]);
    });

    it('still shows the table view without Chart.js', function () {
        expect(
            createBarChart('by-year', ['2022', '2023', '2024'], datasets())
        ).toBeNull();
        expect(document.querySelector('.stat-chart-table')).not.toBeNull();
    });
});

describe('CSV file of a chart', function () {
    afterEach(function () {
        delete global.createCsvButton;
        delete global.statCsvFileName;
    });

    function exportedFileName(canvas, options) {
        document.body.innerHTML = `
            ${canvas}
            <div class="stat-chart-data" data-chart="submissions-by-year-chart"></div>
        `;
        let fileName = null;
        global.statCsvFileName = jest.fn(parts => parts.join('-'));
        global.createCsvButton = jest.fn((label, getData) => {
            fileName = getData().fileName;
            return document.createElement('button');
        });

        createBarChart(
            'submissions-by-year-chart',
            ['2023'],
            datasets(),
            options
        );

        return fileName;
    }

    it('is named after the title of the chart, as shown', function () {
        expect(
            exportedFileName(
                '<canvas id="submissions-by-year-chart" aria-label="Submissions, decisions and publications by year"></canvas>',
                {}
            )
        ).toBe('statistiques-Submissions, decisions and publications by year');
    });

    it('is named after the export name of the canvas, not its accessible label', function () {
        expect(
            exportedFileName(
                '<canvas id="submissions-by-year-chart" aria-label="Submissions by year, for screen readers" data-export-name="Submissions by year"></canvas>',
                {}
            )
        ).toBe('statistiques-Submissions by year');
    });

    it('is named after the name given by the chart', function () {
        expect(
            exportedFileName(
                '<canvas id="submissions-by-year-chart" aria-label="Median delay in days between submission and acceptance | submission and publication"></canvas>',
                { exportName: 'Delays Median' }
            )
        ).toBe('statistiques-Delays Median');
    });

    it('is named after the chart without title', function () {
        expect(
            exportedFileName(
                '<canvas id="submissions-by-year-chart"></canvas>',
                {}
            )
        ).toBe('statistiques-submissions-by-year');
    });
});

describe('number of articles of a value', function () {
    const delays = [
        { label: 'Delay', data: [57, 162, null], counts: [4, 1, null] },
    ];
    const format = value =>
        value === null || value === undefined ? '–' : value + ' jours';

    it('is written in the singular or the plural, empty when unknown', function () {
        expect(statArticlesText(4)).toBe('4 articles');
        expect(statArticlesText(1)).toBe('1 article');
        expect(statArticlesText(null)).toBe('');
    });

    it('follows the value in the tooltip', function () {
        const label = buildBarChartConfig(['2023', '2024', '2025'], delays, {
            format: format,
        }).options.plugins.tooltip.callbacks.label;

        expect(label({ datasetIndex: 0, dataIndex: 0 })).toBe(
            'Delay : 57 jours (4 articles)'
        );
        expect(label({ datasetIndex: 0, dataIndex: 2 })).toBe('Delay : –');
    });

    it('follows the value in the table view', function () {
        const rows = Array.from(
            buildChartTable(
                'Delays',
                ['2023', '2024'],
                delays,
                format
            ).querySelectorAll('tbody tr')
        ).map(tr => tr.children[1].textContent);

        expect(rows).toEqual([
            '57 jours (4 articles)',
            '162 jours (1 article)',
        ]);
    });

    it('leaves the tooltip of the series without counts unchanged', function () {
        expect(
            buildBarChartConfig(['2022'], datasets()).options.plugins.tooltip
                .callbacks
        ).toBeUndefined();
    });
});
