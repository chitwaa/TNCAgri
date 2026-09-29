/**
 * FFMS Performance — task completion and attendance per worker over the last 90 days, plus manager
 * reviews. Management only: workers and accountants never see this, and there are no pay figures.
 */
(function () {
    "use strict";
    var S = FFMS.sections, f = S.fmt, src = S.src, p = FFMS.page;

    var overview = {
        id: "overview", title: "Team performance", resource: "labour_performance", endpoint: "/labour-performance", readOnly: true,
        pick: function (d) { return d.employees || []; }, searchPlaceholder: "Search…", search: false,
        hint: "Based on the last 90 days of recorded tasks and attendance, plus review ratings.",
        empty: "No employees on this farm yet.",
        summary: function (rows) {
            var withTasks = rows.filter(function (r) { return r.completion_pct != null; }), avg = withTasks.length ? Math.round(withTasks.reduce(function (t, r) { return t + r.completion_pct; }, 0) / withTasks.length) : null;
            var att = rows.filter(function (r) { return r.attendance_pct != null; }), avgA = att.length ? Math.round(att.reduce(function (t, r) { return t + r.attendance_pct; }, 0) / att.length) : null;
            return [{ label: "Team size", value: rows.length }, { label: "Tasks completed", value: avg != null ? avg + "%" : "—" }, { label: "Attendance", value: avgA != null ? avgA + "%" : "—" }];
        },
        columns: [
            { label: "Employee", render: function (r) { return f.sub(r.name, r.role); } },
            { label: "Tasks done", render: function (r) { return r.tasks_total > 0 ? f.bar(r.completion_pct, r.completion_pct < 50 ? "bad" : (r.completion_pct < 75 ? "warn" : "")) + "<div class='cell-sub'>" + r.tasks_done + " of " + r.tasks_total + "</div>" : "<span class='cell-sub'>No tasks</span>"; } },
            { label: "Attendance", render: function (r) { return r.attendance_pct != null ? f.bar(r.attendance_pct, r.attendance_pct < 70 ? "bad" : (r.attendance_pct < 90 ? "warn" : "")) + "<div class='cell-sub'>" + r.days_present + " present, " + r.days_absent + " absent</div>" : "<span class='cell-sub'>No records</span>"; } },
            { label: "Rating", render: function (r) { return r.avg_rating != null ? "<strong>" + f.num(r.avg_rating, 1) + "</strong> / 5<div class='cell-sub'>Latest " + r.last_rating + "</div>" : "<span class='cell-sub'>Not reviewed</span>"; } },
            { label: "Farm", render: function (r) { return f.txt(r.farm_name); } }
        ]
    };

    var reviews = {
        id: "reviews", title: "Reviews", resource: "employee_reviews", endpoint: "/employee-reviews", newLabel: "Add review",
        searchPlaceholder: "Search employee or period…", empty: "No reviews yet.", emptyHelp: "A short review each quarter gives the numbers some context.",
        columns: [
            { label: "Date", render: function (r) { return f.date(r.review_date); } },
            { label: "Employee", render: function (r) { return f.sub(r.employee_name, r.employee_role); } },
            { label: "Period", render: function (r) { return p.escHtml(r.period_label); } },
            { label: "Rating", render: function (r) { return "<strong>" + r.rating + "</strong> / 5"; } },
            { label: "Notes", render: function (r) { return f.txt(r.notes); } },
            { label: "By", render: function (r) { return f.txt(r.reviewed_by_name); } }
        ],
        fields: [
            { name: "employee_id", label: "Employee", type: "select", source: src.employees, required: true, createOnly: true, wide: true },
            { name: "period_label", label: "Period", type: "text", required: true, placeholder: "e.g. Q3 2026" },
            { name: "review_date", label: "Date", type: "date", required: true, default: S.today },
            { name: "rating", label: "Rating", type: "select", required: true, options: [["5", "5 - Excellent"], ["4", "4 - Good"], ["3", "3 - Meets expectations"], ["2", "2 - Needs improvement"], ["1", "1 - Poor"]] },
            { name: "notes", label: "Notes", type: "textarea" }
        ]
    };

    S.mount("secHost", [overview, reviews]);
})();
