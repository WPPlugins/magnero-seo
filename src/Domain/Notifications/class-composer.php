<?php
/**
 * Makes the text of a message from facts.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * A pure function of the kind of message, the topics, the facts, the time and the level of detail. It builds the text ONLY from whole numbers, the fixed words of closed lists and times: no page address, path, title or
 * content, no IP address, query, user name or email address ever enters it, and the one outside text it takes (the name of the site) goes through Message::scrub() first. The same function makes the preview, the alert
 * and the summary, so what a person previews is what is sent.
 *
 * What it says is bounded by what is known. A topic whose facts are UNKNOWN says "unknown" and why (never zero); STALE facts say that they are old and when they were taken; an audit that did not look at everything
 * says what it could not look at; the 404 summary says that its numbers are stored URLs and cumulative counters, never the requests of a period. Dates are in UTC, ages are spelled out.
 *
 * The lines that matter come first and the optional ones (the ignored findings, the most frequent rules, the notes) are added only while the text stays within the bound of the channel; when something had to be left
 * out, the message is marked as truncated and says so in a line of its own.
 */
final class Composer {

	/**
	 * The words for a note of a topic whose facts are unknown.
	 */
	private const NOTES = array(
		'never_run'         => 'no audit run has finished yet',
		'unreadable'        => 'the stored audit could not be read',
		'not_measured'      => 'it was not measured',
		'monitor_off'       => 'the monitor is switched off',
		'table_unavailable' => 'the 404 table could not be read',
	);

	/**
	 * The words for the codes of the sitemap topic.
	 */
	private const SITEMAP = array(
		'serving'          => 'Magnero SEO serves the sitemap of this site',
		'module_off'       => 'the Sitemap module is off, so Magnero SEO serves no sitemap and leaves the sitemap of WordPress as it is',
		'site_hidden'      => 'the site asks search engines to stay away, so no sitemap is served',
		'other_plugin'     => 'another SEO plugin is in charge, so Magnero SEO serves no sitemap',
		'robots_added'     => 'robots.txt names the sitemap address',
		'robots_opted_out' => 'robots.txt does not name the sitemap address (switched off in the settings)',
		'robots_file'      => 'a robots.txt file exists next to WordPress and is served as it is, so the sitemap address is not added to it',
		'cache_shared'     => 'the lists of the sitemap files are kept in a persistent object cache',
		'cache_request'    => 'there is no persistent object cache, so every sitemap request reads the content again',
	);

	/**
	 * Makes a message.
	 *
	 * @param string             $kind    DIGEST, ALERT or MANUAL.
	 * @param string             $period  The period or the event (its name decides the label of a summary).
	 * @param array<int, string> $topics  The topics to cover.
	 * @param Facts              $facts   The facts now.
	 * @param int                $now     The time.
	 * @param string             $privacy Settings::NUMBERS or Settings::RULES.
	 * @param string             $site    The name of the site as WordPress has it (cleaned here).
	 *
	 * @phpstan-param list<string> $topics
	 */
	public static function compose( string $kind, string $period, array $topics, Facts $facts, int $now, string $privacy, string $site ): Message {
		$name  = Message::scrub( $site, Limits::SITE_NAME_CHARS );
		$name  = '' === $name ? 'this site' : $name;
		$label = self::label( $kind, $period );
		$head  = array( $name . ' - ' . $label, 'Measured: ' . self::stamp( $now ) . '.' );
		$text  = self::period_text( $period );

		if ( '' !== $text && Delivery::DIGEST === $kind ) {
			$head[] = 'Period: ' . $text . '.';
		}

		$must  = array();
		$extra = array();
		$cover = array();

		foreach ( Topic::all() as $topic ) {
			if ( ! in_array( $topic, $topics, true ) ) {
				continue;
			}

			$section = self::section( $topic, $facts->get( $topic ), $now, $privacy, Delivery::ALERT === $kind );
			$must    = array_merge( $must, $section['lines'] );
			$extra   = array_merge( $extra, $section['extra'] );
			$cover[] = $topic;
		}

		$foot    = array(
			'Numbers are exact counts from the stored data of this site; "unknown" means they could not be measured, never zero.',
			'Sent by Magnero SEO because an administrator of this site chose it. This message names no page, path, address or person.',
		);
		$subject = Message::scrub( '[Magnero SEO] ' . $name . ': ' . $label, Limits::SUBJECT_CHARS );
		$fit     = self::fit( $head, $must, $extra, $foot, Limits::SLACK_TEXT_CHARS - mb_strlen( $subject, 'UTF-8' ) - 40 );

		return new Message( $subject, $fit['lines'], $cover, $fit['truncated'] );
	}

	/**
	 * What kind of message it is, in words.
	 *
	 * @param string $kind   DIGEST, ALERT or MANUAL.
	 * @param string $period The period or the event.
	 */
	private static function label( string $kind, string $period ): string {
		if ( Delivery::ALERT === $kind ) {
			return 'alert';
		}

		if ( Delivery::DIGEST === $kind ) {
			return str_starts_with( $period, 'w:' ) ? 'weekly summary' : 'daily summary';
		}

		return 'summary';
	}

	/**
	 * The words for a period name: a day or a week; empty for anything else.
	 *
	 * @param string $period The period name.
	 */
	private static function period_text( string $period ): string {
		if ( 1 === preg_match( '/^d:(\d{4}-\d{2}-\d{2})/D', $period, $match ) ) {
			return $match[1] . ' (site date)';
		}

		return 1 === preg_match( '/^w:(\d{4}-W\d{2})/D', $period, $match ) ? 'week ' . $match[1] . ' (site time)' : '';
	}

	/**
	 * A time as text, in UTC.
	 *
	 * @param int $time The Unix time.
	 */
	private static function stamp( int $time ): string {
		return gmdate( 'Y-m-d H:i', max( 0, $time ) ) . ' UTC';
	}

	/**
	 * A span of seconds in words: minutes under an hour, hours under a day, days otherwise (never less than a minute).
	 *
	 * @param int $seconds The seconds.
	 */
	private static function age( int $seconds ): string {
		$seconds = max( 0, $seconds );

		if ( $seconds < 3600 ) {
			$n = max( 1, intdiv( $seconds, 60 ) );

			return $n . ( 1 === $n ? ' minute' : ' minutes' );
		}

		if ( $seconds < 86400 ) {
			$n = intdiv( $seconds, 3600 );

			return $n . ( 1 === $n ? ' hour' : ' hours' );
		}

		$n = intdiv( $seconds, 86400 );

		return $n . ( 1 === $n ? ' day' : ' days' );
	}

	/**
	 * A number as text; "unknown" when it was not measured.
	 *
	 * @param int|null $value The number.
	 */
	private static function num( ?int $value ): string {
		return null === $value ? 'unknown' : (string) $value;
	}

	/**
	 * The words for the note of facts that are unknown.
	 *
	 * @param string $note The fixed word.
	 */
	private static function note_text( string $note ): string {
		return self::NOTES[ $note ] ?? 'it is not available';
	}

	/**
	 * The lines of one topic: the ones that matter and the optional ones.
	 *
	 * @param string     $topic The topic.
	 * @param TopicFacts $facts The facts of the topic.
	 * @param int        $now   The time.
	 * @param string     $level Settings::NUMBERS or Settings::RULES.
	 * @param bool       $alert Whether the message is an alert (it says what it is about).
	 * @return array{lines: list<string>, extra: list<string>}
	 */
	private static function section( string $topic, TopicFacts $facts, int $now, string $level, bool $alert ): array {
		if ( Topic::SEO_ALERT === $topic ) {
			return self::audit( $facts, $now, $level, $alert );
		}

		if ( Topic::SITEMAP_ALERT === $topic ) {
			return self::sitemap( $facts, $alert );
		}

		return self::notfound( $facts );
	}

	/**
	 * The lines of the audit topic.
	 *
	 * @param TopicFacts $facts The facts.
	 * @param int        $now   The time.
	 * @param string     $level Settings::NUMBERS or Settings::RULES.
	 * @param bool       $alert Whether the message is an alert.
	 * @return array{lines: list<string>, extra: list<string>}
	 */
	private static function audit( TopicFacts $facts, int $now, string $level, bool $alert ): array {
		if ( TopicFacts::UNKNOWN === $facts->state ) {
			return array(
				'lines' => array( 'SEO audit: unknown (' . self::note_text( $facts->note ) . ').' ),
				'extra' => array(),
			);
		}

		$state = TopicFacts::STALE === $facts->state ? 'STALE: older than ' . intdiv( Limits::STALE_AUDIT, 86400 ) . ' days, so the numbers describe that moment and not now' : 'current';
		$lines = array();

		if ( $alert ) {
			$lines[] = 'Reason: the last audit run finished with ' . self::num( $facts->number( 'critical' ) ) . ' critical findings.';
		}

		$lines[] = 'SEO audit (' . $state . '): the last run finished ' . self::stamp( $facts->source_at ) . ', ' . self::age( $now - $facts->source_at ) . ' ago.';
		$lines[] = 'Findings: ' . self::num( $facts->number( 'critical' ) ) . ' critical, ' . self::num( $facts->number( 'warning' ) ) . ' warning, ' . self::num( $facts->number( 'info' ) ) . ' info. Posts audited: ' . self::num( $facts->number( 'posts' ) ) . ', without findings: ' . self::num( $facts->number( 'clean' ) ) . '.';

		if ( ! $facts->complete ) {
			$lines[] = 'Incomplete: posts without an analysis ' . self::num( $facts->number( 'missing_analysis' ) ) . ', without a link scan ' . self::num( $facts->number( 'missing_links' ) ) . ', without a complete link graph ' . self::num( $facts->number( 'missing_graph' ) ) . '.';
		}

		$extra = array();

		if ( null !== $facts->number( 'ignored' ) ) {
			$extra[] = 'Findings left out because they are ignored: ' . self::num( $facts->number( 'ignored' ) ) . '.';
		}

		if ( Settings::RULES === $level ) {
			$extra = array_merge( $extra, self::rule_lines( $facts ) );
		}

		return array(
			'lines' => $lines,
			'extra' => $extra,
		);
	}

	/**
	 * The lines of the rule names of the audit (the fixed ids of the rules, with the number of posts that break each, and the site-level findings).
	 *
	 * @param TopicFacts $facts The facts.
	 * @return list<string>
	 */
	private static function rule_lines( TopicFacts $facts ): array {
		$rules = array();

		foreach ( $facts->numbers as $name => $count ) {
			if ( str_starts_with( $name, 'r_' ) && $count > 0 ) {
				$rules[ substr( $name, 2 ) ] = $count;
			}
		}

		arsort( $rules );

		$top   = array_slice( $rules, 0, 5, true );
		$parts = array();

		foreach ( $top as $rule => $count ) {
			$parts[] = $rule . ' (' . $count . ')';
		}

		$lines = array();

		if ( array() !== $parts ) {
			$lines[] = 'Most frequent rules: ' . implode( ', ', $parts ) . '.';
		}

		if ( array() !== $facts->codes ) {
			$lines[] = 'Site-level findings: ' . implode( ', ', array_slice( $facts->codes, 0, 10 ) ) . '.';
		}

		return $lines;
	}

	/**
	 * The lines of the sitemap topic.
	 *
	 * @param TopicFacts $facts The facts.
	 * @param bool       $alert Whether the message is an alert.
	 * @return array{lines: list<string>, extra: list<string>}
	 */
	private static function sitemap( TopicFacts $facts, bool $alert ): array {
		if ( TopicFacts::UNKNOWN === $facts->state ) {
			return array(
				'lines' => array( 'Sitemap: unknown (' . self::note_text( $facts->note ) . ').' ),
				'extra' => array(),
			);
		}

		$lines = array();
		$extra = array();

		if ( $alert ) {
			$lines[] = 'Reason: the sitemap shows a warning.';
		}

		foreach ( $facts->codes as $code ) {
			$words = self::SITEMAP[ $code ] ?? null;

			if ( null === $words ) {
				continue;
			}

			if ( in_array( $code, array( 'site_hidden', 'robots_file' ), true ) ) {
				$lines[] = 'Sitemap warning: ' . $words . '.';
			} elseif ( in_array( $code, array( 'serving', 'module_off', 'other_plugin' ), true ) ) {
				$lines[] = 'Sitemap: ' . $words . '.';
			} else {
				$extra[] = 'Sitemap: ' . $words . '.';
			}
		}

		$extra[] = 'This is what the settings and the site say. No request was made to the network, so it is not what a visitor or a search engine is served.';

		return array(
			'lines' => $lines,
			'extra' => $extra,
		);
	}

	/**
	 * The lines of the 404 topic: stored URLs and cumulative counters, as the table keeps them.
	 *
	 * @param TopicFacts $facts The facts.
	 * @return array{lines: list<string>, extra: list<string>}
	 */
	private static function notfound( TopicFacts $facts ): array {
		if ( TopicFacts::UNKNOWN === $facts->state ) {
			return array(
				'lines' => array( '404 monitor: unknown (' . self::note_text( $facts->note ) . ').' ),
				'extra' => array(),
			);
		}

		$stored = self::num( $facts->number( 'stored' ) );
		$lines  = array( '404 monitor: ' . $stored . ' stored URLs (capacity ' . self::num( $facts->number( 'capacity' ) ) . ', kept up to ' . self::num( $facts->number( 'days' ) ) . ' days).' );
		$capped = $facts->has_code( 'counter_capped' ) ? 'at least ' : '';

		if ( 0 === $facts->number( 'stored' ) ) {
			$lines[] = 'No 404 is stored at the moment.';
		} else {
			$lines[] = 'Largest cumulative counter of a stored URL: ' . $capped . self::num( $facts->number( 'counter_max' ) ) . '. A 404 was last seen ' . self::stamp( $facts->source_at ) . '.';
		}

		return array(
			'lines' => $lines,
			'extra' => array( 'These are stored URLs and cumulative counters since each path was first stored, not the requests of a period. Paths and addresses are never included.' ),
		);
	}

	/**
	 * Puts the lines together within a bound: the head, the lines that matter and the foot always; the optional lines while there is room; when the lines that matter do not fit, the last of them are left out.
	 *
	 * @param array<int, string> $head  The head.
	 * @param array<int, string> $must  The lines that matter.
	 * @param array<int, string> $extra The optional lines.
	 * @param array<int, string> $foot  The foot.
	 * @param int                $room  The most characters.
	 * @return array{lines: list<string>, truncated: bool}
	 *
	 * @phpstan-param list<string> $head
	 * @phpstan-param list<string> $must
	 * @phpstan-param list<string> $extra
	 * @phpstan-param list<string> $foot
	 */
	private static function fit( array $head, array $must, array $extra, array $foot, int $room ): array {
		$truncated = false;

		while ( array() !== $must && self::size( array_merge( $head, $must, $foot ) ) > $room ) {
			array_pop( $must );

			$truncated = true;
		}

		$body = array_merge( $head, $must );

		foreach ( $extra as $line ) {
			if ( self::size( array_merge( $body, array( $line ), $foot ) ) <= $room ) {
				$body[] = $line;
			} else {
				$truncated = true;
			}
		}

		if ( $truncated ) {
			$body[] = 'Some lines were left out to keep this message short.';
		}

		return array(
			'lines'     => array_merge( $body, $foot ),
			'truncated' => $truncated,
		);
	}

	/**
	 * The characters of some lines joined by line breaks.
	 *
	 * @param array<int, string> $lines The lines.
	 *
	 * @phpstan-param list<string> $lines
	 */
	private static function size( array $lines ): int {
		return mb_strlen( implode( "\n", $lines ), 'UTF-8' );
	}
}
