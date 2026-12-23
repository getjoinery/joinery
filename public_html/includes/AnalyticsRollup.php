<?php
/**
 * The reporting seam between raw visitor events and their rolled-up summary.
 *
 * Recent page views live as individual rows in vse_visitor_events; page views
 * older than the retention window live as daily totals in vsr_visitor_stats_rollup
 * (see VisitorEvent::rollupAndPrunePageViews). A report that spans the boundary
 * must read both. This class hands it one relation that unions the two, so each
 * report is written against a single shape instead of branching by hand.
 *
 * The union is seamless because the purge maintains the invariant that a day is
 * in exactly one side: it rolls a day up and deletes that day's raw rows in the
 * same transaction, so no day is ever counted twice and none falls in a gap. No
 * report needs to know the retention setting to read across the boundary.
 *
 * Counting visitors across the seam:
 *   Raw rows carry a real visitor id; rollup rows carry only an event count and a
 *   NULL visitor id. VISITORS counts distinct real visitors where the rows are
 *   raw and falls back to the event count where they are rolled up. The ranking a
 *   report shows is preserved; only the absolute number changes meaning — page
 *   views, not unique people — for the rolled-up portion. proxy_boundary() gives
 *   the date before which that substitution applies, for a report that labels it.
 */
class AnalyticsRollup {

	/**
	 * Visitor measure across the raw/rollup seam. Distinct real visitors for the
	 * raw (recent) rows, plus the event-count stand-in for the rolled-up rows.
	 * Select it from pageview_relation(), which exposes vid and cnt.
	 */
	const VISITORS = 'COUNT(DISTINCT vid) + COALESCE(SUM(CASE WHEN vid IS NULL THEN cnt ELSE 0 END), 0)';

	/**
	 * A page-view relation spanning raw rows and rollup rows over [:av_start,
	 * :av_end] (both bound as 'Y-m-d H:i:s' timestamp strings; a date column
	 * compares against them cleanly). Only true page views (TYPE_PAGE_VIEW) are
	 * included — the cookie-consent and coupon-attempt rows that share the purge
	 * are not visitor traffic.
	 *
	 * Exposed columns: d (date), page, source, campaign, medium, content,
	 * is_404 (bool), vid (visitor id, NULL for rolled-up rows), cnt (1 raw / the
	 * event count rolled up).
	 *
	 * Wrap it in an outer query that GROUPs by whatever key the report needs and
	 * measures with VISITORS. Bind :av_start and :av_end once.
	 */
	public static function pageview_relation() {
		$pv = (int) VisitorEvent::TYPE_PAGE_VIEW;
		return "(
			SELECT date(vse_timestamp) AS d, vse_page AS page, vse_source AS source,
			       vse_campaign AS campaign, vse_medium AS medium, vse_content AS content,
			       COALESCE(vse_is_404, FALSE) AS is_404, vse_visitor_id AS vid, 1::bigint AS cnt
			FROM vse_visitor_events
			WHERE vse_type = {$pv}
			  AND vse_timestamp >= :av_start AND vse_timestamp <= :av_end
			UNION ALL
			SELECT vsr_day AS d, vsr_page AS page, vsr_source AS source,
			       vsr_campaign AS campaign, vsr_medium AS medium, vsr_content AS content,
			       COALESCE(vsr_is_404, FALSE) AS is_404, NULL::varchar AS vid, vsr_event_count AS cnt
			FROM vsr_visitor_stats_rollup
			WHERE vsr_type = {$pv}
			  AND vsr_day >= :av_start AND vsr_day <= :av_end
		) pv";
	}

	/**
	 * The days a report covers, from what its two date boxes sent. Both the
	 * first and the last day count in full. A box left empty, or holding
	 * something that is not a date, reads as its default: $default_start for
	 * the first day, today for the last.
	 *
	 * @param mixed  $typed_start    what the start box sent
	 * @param mixed  $typed_end      what the end box sent
	 * @param string $default_start  the start when none was typed, as strtotime() reads it ('-1 months')
	 * @return array{start:string, end:string, from:string, to:string}  start and
	 *         end are the days ('Y-m-d'), for the boxes and any note; from and to
	 *         are the bounds to query between ('Y-m-d H:i:s')
	 */
	public static function date_range($typed_start, $typed_end, $default_start) {
		$start = self::typed_day($typed_start) ?? date('Y-m-d', strtotime($default_start));
		$end   = self::typed_day($typed_end) ?? date('Y-m-d');
		return array(
			'start' => $start,
			'end'   => $end,
			'from'  => $start . ' 00:00:00',
			'to'    => $end . ' 23:59:59',
		);
	}

	/**
	 * A typed day as 'Y-m-d', or NULL when it is not a day of the calendar.
	 * Read as 2026-11-22, or month first: 11-22-2026, 11/22/2026.
	 */
	private static function typed_day($typed) {
		$typed = is_scalar($typed) ? trim((string) $typed) : '';
		if (preg_match('~^(\d{4})-(\d{1,2})-(\d{1,2})$~', $typed, $m)) {
			list(, $year, $month, $day) = $m;
		} elseif (preg_match('~^(\d{1,2})[-/](\d{1,2})[-/](\d{4})$~', $typed, $m)) {
			list(, $month, $day, $year) = $m;
		} else {
			return null;
		}
		return checkdate((int) $month, (int) $day, (int) $year)
			? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
	}

	/**
	 * The date before which visitor counts are the event-count stand-in rather
	 * than distinct people — i.e. the oldest day still kept raw. NULL when
	 * retention is off (window 0), because then nothing is ever rolled up.
	 *
	 * A report compares its requested start against this to decide whether to
	 * show the "counts before X are page views, not unique visitors" note.
	 *
	 * @return string|null  'Y-m-d', or NULL when retention is disabled
	 */
	public static function proxy_boundary() {
		$days = (int) Globalvars::get_instance()->get_setting('analytics_retention_days');
		if ($days <= 0) {
			return null;
		}
		return date('Y-m-d', strtotime('-' . $days . ' days'));
	}

	/**
	 * The one-line note a report shows when its range reaches back before the
	 * boundary, or '' when it does not (or retention is off). Centralised so the
	 * wording is identical on every analytics page.
	 *
	 * @param string $startdate  the first day the report covers, as its date box sent it
	 * @return string
	 */
	public static function proxy_notice($startdate) {
		$boundary = self::proxy_boundary();
		$start = self::typed_day($startdate);
		if ($boundary === null || $start === null || $start >= $boundary) {
			return '';
		}
		return 'Visitor counts before ' . $boundary . ' are page-view counts, not unique visitors — '
			. 'individual visitor detail is not kept past the analytics retention window. '
			. 'Conversion totals and revenue are exact for the whole range.';
	}
}
