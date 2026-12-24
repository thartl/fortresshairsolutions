<?php
/** Quick Form community blocklist: literal matching and lazy per-request snapshot. */
declare(strict_types=1);

namespace PWire\NativeBlocks\QuickForm\Blocklist;

/** The source is one literal term per line. Punctuation, # and regex metacharacters are data. */
function normalized_rule_lines(string $text): iterable {
	if (str_starts_with($text, "\xEF\xBB\xBF")) {
		$text = substr($text, 3);
	}
	$lines = preg_split('/\r\n|\n|\r/', $text, -1, PREG_SPLIT_NO_EMPTY);
	if ($lines === false) {
		throw new \RuntimeException('blocklist_pcre_error');
	}
	$valid_text = valid_utf8($text);
	$has_controls = rule_regex_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text);
	foreach ($lines as $line) {
		$line = trim($line, " \t");
		if ($line === '' || strlen($line) > MAX_LINE_BYTES || (!$valid_text && !valid_utf8($line))
			|| ($has_controls && rule_regex_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $line))) {
			continue;
		}
		yield $line;
	}
}

function parse_rules(string $text): array {
	$rules = [];
	foreach (normalized_rule_lines($text) as $term) {
		$key = ':' . strtolower($term); // Prefix avoids PHP numeric-key coercion.
		$rules[$key] ??= $term;
	}
	return array_values($rules);
}

function rule_regex_match(string $pattern, string $text): bool {
	$result = @preg_match($pattern, $text);
	if ($result === false) {
		throw new \RuntimeException('blocklist_pcre_error');
	}
	return $result === 1;
}

function valid_utf8(string $text): bool {
	if (@preg_match('//u', $text) === 1) {
		return true;
	}
	if (preg_last_error() !== PREG_BAD_UTF8_ERROR) {
		throw new \RuntimeException('blocklist_pcre_error');
	}
	return false;
}

function ascii_only(string $text): bool {
	return !rule_regex_match('/[^\x00-\x7F]/', $text);
}

/** PCRE uses simple Unicode case folding; no mbstring dependency. */
function literal_pattern(string $term, bool $exact = false): string {
	$quoted = preg_quote($term, '~');
	return $exact ? '~\A' . $quoted . '\z~iu' : '~' . $quoted . '~iu';
}

final class Matcher {
	/** Each group maps a folded literal (prefixed) to the original term. */
	private array $groups = [];
	private int $count = 0;
	private array $regexChunks = [];

	/** Construct once per submission request or entire historical-analysis run. */
	public function __construct(string $upstream, string $additions = '', string $exclusions = '') {
		$excluded = [];
		$unicode_exclusions = [];
		$exclusions = parse_rules($exclusions);
		foreach ($exclusions as $term) {
			$excluded[':' . strtolower($term)] = true;
			if (!ascii_only($term)) {
				$unicode_exclusions[] = $term;
			}
		}
		$all_exclusions = self::patterns($exclusions, true);
		$unicode_exclusions = self::patterns($unicode_exclusions, true);
		foreach (['local' => $additions, 'community' => $upstream] as $source => $text) {
			$this->groups[$source] = ['ascii' => [], 'unicode' => []];
			foreach (normalized_rule_lines($text) as $term) {
				$key = ':' . strtolower($term);
				$ascii = ascii_only($term);
				$group = $ascii ? 'ascii' : 'unicode';
				if (isset($excluded[$key]) || isset($this->groups['local'][$group][$key]) || isset($this->groups[$source][$group][$key])) {
					continue;
				}
				$patterns = $ascii ? $unicode_exclusions : $all_exclusions;
				if ($patterns && self::match_patterns($patterns, $term, true) !== null) {
					continue;
				}
				$this->groups[$source][$group][$key] = $term;
				++$this->count;
			}
		}
	}

	public function count(): int {
		return $this->count;
	}

	/** Bounded alternations are a prefilter. Resolve rules in source order on a hit or error. */
	private static function patterns(array $rules, bool $exact = false): array {
		$chunks = $terms = $quoted = [];
		$size = 0;
		$prefix = $exact ? '~\A(?:' : '~(?:';
		$suffix = $exact ? ')\z~iu' : ')~iu';
		foreach ($rules as $term) {
			$part = preg_quote($term, '~');
			if ($terms && ($size + strlen($part) > 6000 || count($terms) >= 128)) {
				$chunks[] = [$prefix . implode('|', $quoted) . $suffix, $terms];
				$terms = $quoted = [];
				$size = 0;
			}
			$terms[] = $term;
			$quoted[] = $part;
			$size += strlen($part) + 1;
		}
		if ($terms) {
			$chunks[] = [$prefix . implode('|', $quoted) . $suffix, $terms];
		}
		return $chunks;
	}

	private static function match_patterns(array $chunks, string $value, bool $exact = false): ?string {
		foreach ($chunks as [$pattern, $terms]) {
			if (@preg_match($pattern, $value) === 0) {
				continue;
			}
			foreach ($terms as $term) {
				if (rule_regex_match(literal_pattern($term, $exact), $value)) {
					return $term;
				}
			}
		}
		return null;
	}

	private function unicode_match(string $source, string $value, bool $ascii): ?string {
		$kind = $ascii ? 'ascii_subject' : 'unicode_subject';
		if (!isset($this->regexChunks[$source][$kind])) {
			$rules = $this->groups[$source]['unicode'];
			if ($ascii) {
				// Only the Kelvin sign and long s can make a Unicode literal match ASCII.
				$rules = array_filter($rules, static fn ($term) => ascii_only(strtr($term, ['K' => 'k', 'ſ' => 's'])));
			}
			$this->regexChunks[$source][$kind] = self::patterns($rules);
		}
		return self::match_patterns($this->regexChunks[$source][$kind], $value);
	}

	/** Short values can cheaply prove no ASCII literal exists without visiting the whole list. */
	private static function has_ascii_candidate(array $rules, string $value): bool {
		$length = strlen($value);
		for ($offset = 0; $offset < $length; ++$offset) {
			for ($size = 1; $size <= $length - $offset; ++$size) {
				if (isset($rules[':' . substr($value, $offset, $size)])) {
					return true;
				}
			}
		}
		return false;
	}

	/** Caller supplies only active, validated fields. Local rules, field order, ASCII group,
	 * then Unicode group determine precedence; within a group preserve source order. */
	public function match(array $fields): ?array {
		$prepared = [];
		foreach ($fields as $field => $value) {
			if (!is_string($field) || !is_string($value) || $value === '') {
				continue;
			}
			$ascii = ascii_only($value);
			$valid_utf8 = $ascii || valid_utf8($value);
			// Unicode simple case folding has two non-ASCII equivalents of ASCII
			// letters: Kelvin sign and long s. Other Unicode rules use PCRE below.
			$folded = strtolower($value);
			if (!$ascii && $valid_utf8) {
				$folded = strtr($folded, ['K' => 'k', 'ſ' => 's']);
			}
			// A small per-field prefix set avoids rescanning long text for every rule.
			// Build only for long values, where the scan savings justify the overhead.
			$prefixes = null;
			if (strlen($folded) > 128) {
				$prefixes = [];
				for ($i = 0, $end = strlen($folded) - 2; $i < $end; ++$i) {
					$prefixes[':' . substr($folded, $i, 3)] = true;
				}
			}
			$prepared[$field] = ['value' => $value, 'folded' => $folded, 'prefixes' => $prefixes,
				'valid_utf8' => $valid_utf8, 'ascii' => $ascii];
		}
		foreach ($this->groups as $source => $groups) {
			foreach ($prepared as $field => $data) {
				foreach ($groups as $group => $rules) {
					if (!$rules) {
						continue;
					}
					if ($data['valid_utf8'] && $group === 'unicode') {
						$term = $this->unicode_match($source, $data['value'], $data['ascii']);
						if ($term !== null) {
							return ['field' => $field, 'term' => $term, 'source' => $source];
						}
						continue;
					}
					if ($group === 'ascii' && count($rules) > 4000 && strlen($data['folded']) <= 80
						&& !self::has_ascii_candidate($rules, $data['folded'])) {
						continue;
					}
					foreach ($rules as $key => $term) {
						if ($data['prefixes'] !== null && strlen($key) >= 4 && !isset($data['prefixes'][substr($key, 0, 4)])) {
							continue;
						}
						if (strpos($data['folded'], substr($key, 1)) !== false) {
							return ['field' => $field, 'term' => $term, 'source' => $source];
						}
					}
				}
			}
		}
		return null;
	}
}

/**
 * Read only on demand. A cached snapshot is intentional within one request/CLI run.
 * Local rules may still be checked if upstream is unavailable. Never makes HTTP requests.
 */
function load_matcher(): array {
	static $snapshots = [];
	$site = get_current_blog_id();
	if (isset($snapshots[$site])) {
		return $snapshots[$site];
	}
	$raw = raw_blocklist();
	$state = sync_state();
	$upstream_hash = $raw === '' ? '' : hash('sha256', $raw);
	// Only use data validated by a successful data write. A crash between the
	// separate data and metadata writes fails open until synchronization repairs it.
	$available = $upstream_hash !== '' && ($state['sha256'] ?? null) === $upstream_hash;
	$additions = get_option(ADDITIONS_OPTION, '');
	$exclusions = get_option(EXCLUSIONS_OPTION, '');
	$additions = is_string($additions) ? $additions : '';
	$exclusions = is_string($exclusions) ? $exclusions : '';
	$effective_hash = hash('sha256', serialize([1, $available ? $upstream_hash : '', $additions, $exclusions]));
	return $snapshots[$site] = [
		'matcher' => new Matcher($available ? $raw : '', $additions, $exclusions),
		'upstream_available' => $available,
		'upstream_inconsistent' => !$available && ($raw !== '' || !empty($state['sha256'])),
		'upstream_sha256' => $available ? $upstream_hash : null,
		'version' => $effective_hash,
	];
}
