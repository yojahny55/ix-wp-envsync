<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IXES_Planner {

	/**
	 * $mirror (push --mirror, first deploy only): rows, files and tables only the remote has, within the scope, are deleted there.
	 * $drop (push --drop-tables): tables only the remote has that are dropped there even though the baseline does not know them.
	 * $opts['resume']: keep each finished table's remote row hashes, and reuse the ones a failed plan left (IXES_Planstash).
	 * Only a plan that is going to be shown or applied may, never one built to check a saved plan against the remote now.
	 * $opts['say']: callable( string ) that hears how many tables a resumed plan skips.
	 */
	public static function build( array $env, IXES_Client $c, ?IXES_Scope $scope = null, $mirror = false, array $drop = [], array $opts = [] ) {
		global $wpdb;
		if ( $scope === null ) $scope = IXES_Scope::from_array( [], $wpdb->prefix );
		$info = $c->info();
		if ( is_wp_error( $info ) ) return $info;
		$refused = IXES_Pull::prefix_refusal( $info, $wpdb->prefix ) ?: IXES_Env::option_globs_refusal( $env, $info );
		if ( $refused ) return $refused;
		$algo = IXES_Hasher::algo( $info['algos'] );
		$bl   = new IXES_Baseline( ixes_storage_dir() . '/baseline-' . $env['name'] . '.sqlite' );
		$two_way = ! $bl->exists();
		if ( ! $two_way && $bl->meta( 'algo' ) !== $algo ) return new WP_Error( 'algo', 'baseline hash algo differs; pull again' );
		// a baseline recorded in the environment's default scope says nothing about what lies outside it
		$bs = $two_way ? '' : (string) $bl->meta( 'baseline_scope' );
		if ( $bs !== '' && ! IXES_Scope::from_array( [ 'only' => explode( ',', $bs ) ], $wpdb->prefix )->covers( $scope ) ) return new WP_Error( 'baseline_scope', "the {$env['name']} baseline covers only {$bs}: keep the scope inside it, or pull with --only=all first" );
		// with a baseline, what only the remote has is the remote's own work, and the remote wins
		if ( $mirror && ! $two_way ) return new WP_Error( 'mirror_baseline', "--mirror is only for a first deploy: {$env['name']} has a baseline, so what only it has is its own work and stays" );

		list( $extra_prod, $extra_local ) = IXES_Env::extras( $env );
		$local_pairs = self::local_pairs( IXES_Env::local_url(), IXES_Env::local_abspath(), $extra_local, (string) $info['url'], (string) ( $info['abspath'] ?? '' ), $extra_prod );
		$ex = IXES_Pull::excludes( $env );
		// both sides hash byte cells as raw bytes only when the remote can and the baseline agrees; otherwise as before
		$caps  = (array) ( $info['caps'] ?? [] );
		$bytes = IXES_Hasher::bytes_mode( $caps, ! $two_way, $two_way ? null : $bl->meta( 'bytes_hash' ) );
		$cells = $bytes ? [ 'cells' => 1 ] : [];
		$byte_warn = in_array( IXES_Hasher::CAP, $caps, true ) && ! $bytes ? [ "the {$env['name']} baseline predates 0.9.3: rows with binary cells are compared as before until the next pull" ] : [];
		// everything a remote row hash depends on besides its table: another value never reads these tables
		$stash = empty( $opts['resume'] ) ? null : new IXES_Planstash( $env['name'], [ IXES_VERSION, self::env_key( $env ), $scope->to_array(), $algo, $bytes,
			(string) ( $info['plugin'] ?? '' ), (string) ( $info['prefix'] ?? '' ), $wpdb->prefix ] );
		// hub_version .. local: what a later push checks before it reuses this plan instead of building it again (reuse_refusal(), local_change())
		// remote_active_plugins: the push writes active_plugins without any check on the remote, so a reuse needs the list it merged
		$plan = [ 'hub_version' => IXES_VERSION, 'remote_version' => (string) ( $info['plugin'] ?? '' ), 'remote_active_plugins' => array_values( (array) ( $info['active_plugins'] ?? [] ) ), 'env_key' => self::env_key( $env ), 'local' => [ 'tables' => [], 'files' => null, 'local_only' => [], 'remote' => [ 'url' => (string) $info['url'], 'abspath' => (string) ( $info['abspath'] ?? '' ), 'extra' => $extra_prod ] ],
			'bytes_hash' => $bytes, 'env' => $env['name'], 'created' => time(), 'baseline_at' => $two_way ? null : $bl->meta( 'created_at' ), 'algo' => $algo, 'two_way' => $two_way, 'tables' => [], 'files' => [], 'active_plugins' => null, 'remote_hashes' => [], 'conflict_detail' => [], 'scope' => $scope->to_array(), 'new_tables' => [], 'mirror' => (bool) $mirror, 'drop_tables' => [], 'kept_tables' => [] ];
		$mirror_warn = [];

		// tables only this site has (a plugin's own tables on a first deploy): the push creates them, then fills them
		$candidates = $info['tables'];
		$remote_names = array_column( $info['tables'], 'name' );
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) as $name ) {
			if ( strpos( $name, $wpdb->prefix . 'ixes_' ) === 0 || in_array( $name, $remote_names, true ) || ! $scope->table_in( $name ) ) continue;
			$plan['local']['local_only'][] = $name;
			$create = $wpdb->get_row( "SHOW CREATE TABLE `{$name}`", ARRAY_N );
			if ( ! $create ) continue;
			$plan['new_tables'][ $name ] = $create[1];
			$candidates[] = [ 'name' => $name, 'pk' => IXES_Transfer::pk_of( $name ), 'new' => true ];
		}

		$drop_warn = self::plan_drops( $plan, $env, $c, $info, $scope, $bl, $mirror, $drop, $algo, $extra_prod );
		if ( is_wp_error( $drop_warn ) ) return $drop_warn;

		$in_scope = [];
		// empty and small remote tables up front: an empty one costs no request, small ones share requests
		$cheap = []; $count = []; $saved = []; $hashable = 0;
		foreach ( $candidates as $t ) {
			if ( ! empty( $t['new'] ) || ! $scope->table_in( $t['name'] ) || ! IXES_Transfer::valid_table( $t['name'] ) ) continue;
			$count[ $t['name'] ] = isset( $t['rows'] ) ? (int) $t['rows'] : null;
			// an empty table costs nothing to ask for again, so it is never saved nor counted
			if ( $stash && $count[ $t['name'] ] !== 0 ) {
				$hashable++;
				$got = $stash->get( $t['name'], $count[ $t['name'] ] );
				if ( $got !== null ) { $saved[ $t['name'] ] = $got; continue; }
			}
			$cheap[] = $t;
		}
		if ( $saved && isset( $opts['say'] ) ) call_user_func( $opts['say'], 'resuming plan: ' . count( $saved ) . " of {$hashable} tables already hashed" );
		$byte_key_tables = [];
		$pre = self::remote_hashes( $c, $cheap, $caps, $algo, $extra_prod, $bytes, $byte_key_tables );
		if ( is_wp_error( $pre ) ) return $pre;
		if ( $stash ) foreach ( $pre as $n => $rows ) if ( ( $count[ $n ] ?? null ) !== 0 ) $stash->put( $n, $count[ $n ] ?? null, $rows, ! empty( $byte_key_tables[ $n ] ) );
		foreach ( $candidates as $t ) {
			if ( ! $scope->table_in( $t['name'] ) ) continue;
			$in_scope[] = $t['name']; // every in-scope table, not just ones that ended up with diffs, so family_warnings() sees the real --tables list
			$name = $t['name'];
			if ( ! IXES_Transfer::valid_table( $name ) ) continue;
			// the remote names the pk column; only trust it if it is a real local column (it goes into SQL in apply())
			$pk = $t['pk'] === null ? null : IXES_Transfer::safe_pk( $name, $t['pk'] );
			if ( $t['pk'] !== null && ! $pk ) return new WP_Error( 'bad_pk', "remote reports unknown pk column '{$t['pk']}' for {$name}" );
			$remote = []; $byte_keys = ! empty( $byte_key_tables[ $name ] );
			if ( isset( $saved[ $name ] ) ) { $remote = $saved[ $name ]['rows']; $byte_keys = $saved[ $name ]['byte_keys']; }
			elseif ( isset( $pre[ $name ] ) ) $remote = $pre[ $name ];
			elseif ( empty( $t['new'] ) ) {
				$r = $c->paged( '/hash/rows', [ 'table' => $name, 'algo' => $algo, 'extra' => $extra_prod, 'limit' => 5000 ] + $cells, function ( $res ) use ( &$remote, &$byte_keys, $pk ) {
					if ( $pk ) $remote += $res['rows']; else $remote = array_merge( $remote, $res['rows'] );
					if ( ! empty( $res['byte_keys'] ) ) { $byte_keys = true; return false; } // skipped below: no need for the rest
				} );
				if ( is_wp_error( $r ) ) return $r;
				if ( $stash ) $stash->put( $name, $count[ $name ] ?? null, $remote, $byte_keys );
			}
			$local = self::local_rows( $name, $pk, $local_pairs, $algo, $bytes, $byte_keys );
			if ( is_wp_error( $local ) ) return $local;
			$plan['local']['tables'][ $name ] = [ 'pk' => $pk, 'digest' => self::digest( $local ) ];
			$skip = self::byte_key_skip( $plan, $name, $pk, $byte_keys );
			if ( $skip !== null ) { $byte_warn[] = $skip; continue; }

			if ( $pk ) {
				$d = IXES_Differ::diff( $two_way ? [] : $bl->rows( $name ), $local, $remote );
				if ( $mirror ) $d = IXES_Differ::mirror( $d, $local, $remote );
				$d['pk'] = $pk; $d['set_insert'] = [];
				$plan['remote_hashes'][ $name ] = array_intersect_key( $remote, array_flip( array_merge( $d['push'], $d['delete'] ) ) );
				// inserts must exist nowhere on prod: a null expectation means "no row", and stale() flags one that appeared
				foreach ( $d['insert'] as $id ) $plan['remote_hashes'][ $name ][ $id ] = null;
				if ( $name === $wpdb->posts && $d['conflict'] ) {
					foreach ( $d['conflict'] as $id ) $plan['conflict_detail'][ $name ][ $id ] = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_title FROM {$wpdb->posts} WHERE ID = %d", $id ) );
				}
			} else {
				$d = [ 'pk' => null, 'push' => [], 'insert' => [], 'delete' => [], 'conflict' => [], 'kept' => [], 'same' => count( array_intersect( $local, $remote ) ), 'set_insert' => IXES_Differ::diff_set( $local, $remote )['insert'] ];
				// no primary key: --mirror deletes by row hash, which needs a remote that knows the delete_set step
				if ( $mirror ) {
					$gone = array_values( array_unique( array_diff( $remote, $local ) ) );
					if ( $gone && in_array( 'delete_set', (array) ( $info['caps'] ?? [] ), true ) ) $d['set_delete'] = $gone;
					elseif ( $gone ) $mirror_warn[] = "{$name} has no primary key and {$env['name']} runs a plugin older than 0.6.2: --mirror keeps the " . count( $gone ) . ' row(s) only it has';
				}
			}
			if ( $name === $wpdb->options ) {
				$base_ap = $two_way ? [] : self::option_from_baseline_or_local( 'active_plugins', $bl );
				$remote_ap = (array) ( $info['active_plugins'] ?? [] );
				if ( ! empty( $env['exclude_options'] ) ) {
					$n = 0;
					foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options}" ) as $o ) {
						if ( self::option_glob_hit( (array) $env['exclude_options'], $o ) ) $n++;
					}
					$plan['options_excluded'] = [ $name => $n ];
				}
				$local_ap = (array) get_option( 'active_plugins', [] );
				// a plugin whose folder is excluded there is that host's own: the remote keeps its activation state
				$pinned = IXES_Differ::excluded_plugins( array_merge( $base_ap, $local_ap, $remote_ap ), $ex );
				$merged = IXES_Differ::merge_active_plugins( $base_ap, $local_ap, $remote_ap, $pinned );
				// an excluded active_plugins stays as the remote has it: the remote refuses that step and the push rolls back
				$ap_excluded = self::option_glob_hit( (array) ( $env['exclude_options'] ?? [] ), 'active_plugins' );
				if ( ! $ap_excluded && array_values( $merged ) !== array_values( $remote_ap ) ) $plan['active_plugins'] = $merged;
				$plan['active_plugins_excluded'] = array_values( array_filter( $pinned, function ( $p ) use ( $local_ap, $remote_ap ) {
					return in_array( $p, $local_ap, true ) !== in_array( $p, $remote_ap, true );
				} ) );
			}
			if ( $d['push'] || $d['insert'] || $d['delete'] || $d['conflict'] || $d['kept'] || $d['set_insert'] || ! empty( $d['set_delete'] ) ) $plan['tables'][ $name ] = $d;
		}
		$byte_warn = array_merge( $byte_warn, IXES_Transfer::byte_warnings( $caps, $in_scope, $env['name'] ) );
		$plan['warnings'] = array_merge( $scope->family_warnings( $in_scope ), $mirror_warn, $drop_warn, $byte_warn );

		$plan['files'] = [ 'push' => [], 'delete' => [], 'conflict' => [], 'kept' => [] ];
		$plan['remote_file_hashes'] = [];
		if ( $scope->files_wanted() ) {
			$remote_files = []; $remote_sizes = [];
			// sizes only size the rollback copy below; a remote too old to send them leaves $remote_sizes null
			$r = $c->paged( '/hash/files', [ 'excludes' => $ex, 'algo' => $algo, 'limit' => 2000, 'sizes' => true, 'roots' => $scope->roots() ], function ( $res ) use ( &$remote_files, &$remote_sizes ) { $remote_files += $res['files']; if ( isset( $res['sizes'] ) && $remote_sizes !== null ) $remote_sizes += $res['sizes']; else $remote_sizes = null; }, 'cursor' );
			if ( is_wp_error( $r ) ) return $r;
			$remote_files = self::in_scope( IXES_Pull::drop_excluded( $remote_files, $ex ), $scope );
			$local_files  = self::in_scope( IXES_Transfer::local_manifest( $ex, $algo, $scope->roots() ), $scope );
			$plan['local']['files'] = self::digest( $local_files );
			$base_files   = $two_way ? [] : self::in_scope( $bl->files(), $scope );
			$fd = IXES_Differ::diff( $base_files, $local_files, $remote_files );
			if ( $mirror ) $fd = IXES_Differ::mirror( $fd, $local_files, $remote_files );
			$plan['files'] = [ 'push' => array_merge( $fd['push'], $fd['insert'] ), 'delete' => $fd['delete'], 'conflict' => $fd['conflict'], 'kept' => $fd['kept'] ];
			foreach ( array_merge( $plan['files']['push'], $plan['files']['delete'] ) as $rel ) $plan['remote_file_hashes'][ $rel ] = $remote_files[ $rel ] ?? null;
			$plan['snapshot'] = self::snapshot_estimate( array_merge( $plan['files']['push'], $plan['files']['delete'] ), $remote_files, $remote_sizes );
			$big = self::snapshot_warning( $plan['snapshot'], $env['name'] );
			if ( $big ) $plan['warnings'][] = $big;
			// only after env add --remove-exclude took a host's own path back into the sync
			$plan['warnings'] = array_merge( $plan['warnings'], IXES_Mu::host_warnings( $plan['files']['push'], $plan['remote_file_hashes'], $env['name'] ) );
		}
		// the plan is whole: the next one starts from fresh remote hashes
		if ( $stash ) IXES_Planstash::forget( $env['name'] );
		return $plan;
	}

	/**
	 * What the remote copies aside before this push so it can be rolled back: every file the push overwrites or
	 * deletes that it already holds. bytes is null when the remote sent no sizes.
	 * @return array{files:int,bytes:int|null}
	 */
	public static function snapshot_estimate( array $rels, array $remote_files, ?array $remote_sizes ) {
		$files = 0; $bytes = 0;
		foreach ( $rels as $rel ) {
			if ( ! isset( $remote_files[ $rel ] ) ) continue;
			$files++;
			if ( $remote_sizes !== null ) $bytes += (int) ( $remote_sizes[ $rel ] ?? 0 );
		}
		return [ 'files' => $files, 'bytes' => $remote_sizes === null ? null : $bytes ];
	}

	/**
	 * A --mirror push that deletes thousands of files makes a rollback copy just as big on the remote.
	 * Past IXES_SNAPSHOT_WARN_MB (default 200) or IXES_SNAPSHOT_WARN_FILES (default 1000) the plan says so.
	 * @return string|null
	 */
	public static function snapshot_warning( array $snapshot, $env_name ) {
		$mb    = (int) ( defined( 'IXES_SNAPSHOT_WARN_MB' ) ? IXES_SNAPSHOT_WARN_MB : 200 );
		$files = (int) ( defined( 'IXES_SNAPSHOT_WARN_FILES' ) ? IXES_SNAPSHOT_WARN_FILES : 1000 );
		$n = (int) ( $snapshot['files'] ?? 0 ); $b = $snapshot['bytes'] ?? null;
		if ( $n < $files && ( $b === null || $b < $mb * 1048576 ) ) return null;
		$size = $b === null ? '' : ' (' . round( $b / 1048576 ) . ' MB)';
		return "{$env_name} keeps a rollback copy of the {$n} file(s) this push overwrites or deletes{$size} in its storage folder until it is pruned; check the deletes before you confirm";
	}

	/** Local row hashes of $name; $byte_keys turns true when its key holds bytes JSON cannot carry. */
	private static function local_rows( $name, $pk, array $pairs, $algo, $bytes, &$byte_keys ) {
		$local = []; $next = null;
		do {
			$res = IXES_Transfer::hash_rows( $name, $next, 5000, $pairs, $algo, $bytes );
			if ( is_wp_error( $res ) ) return $res;
			if ( $pk ) $local += $res['rows']; else $local = array_merge( $local, $res['rows'] );
			// stop early only when byte_key_skip() will drop the table: without a remote pk the
			// diff runs keyless, and a truncated $local would miss inserts and mirror-delete the rest
			if ( ! empty( $res['byte_keys'] ) ) { $byte_keys = true; if ( $pk ) break; }
			$next = $res['next'];
		} while ( $next !== null );
		return $local;
	}

	// a dry run's plan is reused by the push that follows it for this long; the applier re-checks every remote row and file it touches anyway
	const REUSE_MAX_MIN = 60;

	/** A stable fingerprint of $value; serialize() only feeds md5 here, nothing is ever unserialized. */
	private static function digest( $value ) {
		return md5( serialize( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- hashed, never unserialized
	}

	/** True when an option named $name matches one of the environment's exclude_options globs. */
	private static function option_glob_hit( array $globs, $name ) {
		foreach ( $globs as $g ) if ( fnmatch( $g, (string) $name ) ) return true;
		return false;
	}

	/** The environment settings a plan depends on: a change to any of them means planning again. */
	public static function env_key( array $env ) {
		return self::digest( [ (string) $env['url'], IXES_Pull::excludes( $env ), IXES_Env::extras( $env ), (array) ( $env['exclude_options'] ?? [] ) ] );
	}

	/**
	 * Why $saved cannot stand in for a plan built now with $want (scope, mirror, drop, env_key, baseline_at,
	 * remote_version, algo), or null when it can. The local side is checked apart, by local_change().
	 */
	public static function reuse_refusal( array $saved, array $want, $now, $max_secs = self::REUSE_MAX_MIN * 60 ) {
		if ( empty( $saved['local'] ) ) return 'the plan is older than this hub and records no local fingerprint';
		if ( ( $saved['hub_version'] ?? '' ) !== IXES_VERSION ) return "the plan was made by hub {$saved['hub_version']}, this hub runs " . IXES_VERSION;
		$secs = $now - (int) $saved['created'];
		if ( $secs > $max_secs ) return 'the plan is ' . (int) floor( $secs / 60 ) . ' min old';
		if ( (array) $saved['scope'] != (array) $want['scope'] ) return 'the plan was made with another scope';
		if ( ! empty( $saved['mirror'] ) !== ! empty( $want['mirror'] ) ) return 'the plan was made ' . ( empty( $saved['mirror'] ) ? 'without' : 'with' ) . ' --mirror';
		$asked = array_keys( array_filter( (array) ( $saved['drop_tables'] ?? [] ), function ( $d ) { return ( $d['why'] ?? '' ) === 'asked'; } ) );
		$drop = (array) $want['drop']; sort( $asked ); sort( $drop );
		if ( $asked !== $drop ) return 'the plan was made with other --drop-tables';
		if ( ( $saved['env_key'] ?? '' ) !== $want['env_key'] ) return "the {$saved['env']} environment settings changed since";
		if ( ( $saved['baseline_at'] ?? null ) != $want['baseline_at'] ) return 'the baseline changed since';
		if ( ( $saved['remote_version'] ?? '' ) !== (string) $want['remote_version'] ) return "the remote now runs {$want['remote_version']}";
		if ( ( $saved['algo'] ?? '' ) !== $want['algo'] ) return 'the hash algo changed';
		if ( ! isset( $saved['remote_active_plugins'] ) || array_values( (array) $saved['remote_active_plugins'] ) !== array_values( (array) $want['remote_active_plugins'] ) ) return "the active plugins on {$saved['env']} changed since";
		// rows of a table without a primary key go up with nothing to check them against: a second push would insert them twice
		$applied = (array) get_option( 'ixes_applied_plans', [] );
		$stamp = self::stamp( $saved );
		if ( isset( $applied[ $stamp ] ) ) return "that plan was already pushed (job {$applied[ $stamp ]})";
		return null;
	}

	private static function stamp( array $plan ) { return $plan['env'] . '@' . (int) $plan['created']; }

	/** Records that $plan went up as $job, so reuse_refusal() never lets it go up again. */
	public static function mark_applied( array $plan, $job ) {
		$applied = (array) get_option( 'ixes_applied_plans', [] );
		$applied[ self::stamp( $plan ) ] = (string) $job;
		update_option( 'ixes_applied_plans', array_slice( $applied, -50, null, true ), false );
	}

	/** What a plan built now with these flags would be checked against, for reuse_refusal(). One /info call, which the client keeps. */
	public static function want( array $env, IXES_Client $c, IXES_Scope $scope, $mirror, array $drop ) {
		global $wpdb;
		$info = $c->info();
		if ( is_wp_error( $info ) ) return $info;
		$refused = IXES_Pull::prefix_refusal( $info, $wpdb->prefix );
		if ( $refused ) return $refused;
		$bl = new IXES_Baseline( ixes_storage_dir() . '/baseline-' . $env['name'] . '.sqlite' );
		return [ 'scope' => $scope->to_array(), 'mirror' => (bool) $mirror, 'drop' => $drop, 'env_key' => self::env_key( $env ),
			'baseline_at' => $bl->exists() ? $bl->meta( 'created_at' ) : null, 'remote_version' => (string) ( $info['plugin'] ?? '' ), 'algo' => IXES_Hasher::algo( $info['algos'] ),
			'remote_active_plugins' => array_values( (array) ( $info['active_plugins'] ?? [] ) ) ];
	}

	/** What changed on this side since $plan was built, or null. Hashes the local rows and files again; asks the remote nothing. */
	public static function local_change( array $plan, array $env ) {
		global $wpdb;
		if ( empty( $plan['local'] ) ) return 'the plan is older than this hub and records no local fingerprint';
		$scope = IXES_Scope::from_array( (array) ( $plan['scope'] ?? [] ), $wpdb->prefix );
		$remote_names = array_keys( array_diff_key( $plan['local']['tables'], array_flip( $plan['local']['local_only'] ) ) );
		$only = [];
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) as $name ) {
			if ( strpos( $name, $wpdb->prefix . 'ixes_' ) === 0 || in_array( $name, $remote_names, true ) || ! $scope->table_in( $name ) ) continue;
			$only[] = $name;
		}
		$new = array_diff( $only, $plan['local']['local_only'] );
		if ( $new ) return 'new local table ' . implode( ', ', $new );
		// the digests were taken with the remote's placeholders too (local_pairs()): without them a row linking to the remote reads as changed
		if ( ! isset( $plan['local']['remote']['url'] ) ) return 'the plan does not record the remote URL its local rows were hashed with';
		$r = $plan['local']['remote'];
		list( , $extra_local ) = IXES_Env::extras( $env );
		$pairs = self::local_pairs( IXES_Env::local_url(), IXES_Env::local_abspath(), $extra_local, (string) $r['url'], (string) ( $r['abspath'] ?? '' ), array_map( 'strval', (array) ( $r['extra'] ?? [] ) ) );
		foreach ( $plan['local']['tables'] as $name => $t ) {
			if ( ! IXES_Transfer::valid_table( $name ) ) return "{$name} is gone here";
			$byte_keys = false;
			$local = self::local_rows( $name, $t['pk'], $pairs, $plan['algo'], ! empty( $plan['bytes_hash'] ), $byte_keys );
			if ( is_wp_error( $local ) ) return $local->get_error_message();
			if ( self::digest( $local ) !== $t['digest'] ) return "{$name} changed here";
		}
		if ( $plan['local']['files'] !== null ) {
			$ex = IXES_Pull::excludes( $env );
			$files = self::in_scope( IXES_Transfer::local_manifest( $ex, $plan['algo'], $scope->roots() ), $scope );
			if ( self::digest( $files ) !== $plan['local']['files'] ) return 'local files changed';
		}
		return null;
	}

	private static function latest_path( $env ) { return ixes_storage_dir() . '/plans/plan-' . $env . '-latest.json'; }

	/** The plan a push --dry-run or a diff leaves for the push after it. */
	public static function save_latest( array $plan ) {
		wp_mkdir_p( ixes_storage_dir() . '/plans' );
		$path = self::latest_path( $plan['env'] );
		file_put_contents( $path, json_encode( $plan ) );
		return $path;
	}
	public static function load_latest( $env ) {
		$path = self::latest_path( $env );
		$p = is_file( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null;
		return is_array( $p ) ? $p : null;
	}
	public static function forget_latest( $env ) { $path = self::latest_path( $env ); if ( is_file( $path ) ) unlink( $path ); }

	/**
	 * How this side hashes its rows for a diff against a remote. The remote's own URL, path and extra values count as
	 * placeholders here too: a push leaves them as they are, and the remote reads them as its placeholders, so a row
	 * that carries one must hash the same on both sides or it shows as changed after every push.
	 */
	public static function local_pairs( $url, $abspath, array $extra_local, $remote_url, $remote_abspath = '', array $extra_prod = [] ) {
		$pairs = array_merge( IXES_Hasher::placeholders( $url, $abspath, $extra_local ), IXES_Hasher::placeholders( $remote_url, $remote_abspath, $extra_prod ) );
		$pairs = array_values( array_filter( $pairs, function ( $p ) { return $p[0] !== '' && $p[0] !== '//'; } ) );
		usort( $pairs, function ( $a, $b ) { return strlen( $b[0] ) - strlen( $a[0] ); } );
		return $pairs;
	}

	/**
	 * Tables only the remote has, in scope: which ones the push drops there ($plan['drop_tables'], with the rows
	 * the remote must still hold for the drop to go ahead) and which stay as the remote's own ($plan['kept_tables']).
	 * @return string[]|WP_Error warnings
	 */
	private static function plan_drops( array &$plan, array $env, IXES_Client $c, array $info, IXES_Scope $scope, IXES_Baseline $bl, $mirror, array $drop, $algo, array $extra ) {
		global $wpdb;
		$local = array_flip( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) );
		$only = []; $foreign = [];
		$remote_names = array_column( $info['tables'], 'name' );
		foreach ( $info['tables'] as $t ) {
			$n = (string) $t['name'];
			if ( isset( $local[ $n ] ) || strpos( $n, $wpdb->prefix ) !== 0 || strpos( $n, $wpdb->prefix . 'ixes_' ) === 0 || ! preg_match( '/^[A-Za-z0-9_]+$/', $n ) || ! $scope->table_in( $n ) ) continue;
			// wp_old_posts, wp_2_options: another install sharing the database, never this sync's to drop
			if ( IXES_Droptable::other_install( $n, $wpdb->prefix, $remote_names ) !== null ) { $foreign[] = $n; continue; }
			$only[ $n ] = $t;
		}
		foreach ( $drop as $n ) {
			if ( in_array( $n, $foreign, true ) ) return new WP_Error( 'drop_tables', "--drop-tables: {$n} belongs to another WordPress install sharing {$env['name']}'s database (" . IXES_Droptable::other_install( $n, $wpdb->prefix, $remote_names ) . '), never dropped' );
			if ( ! isset( $only[ $n ] ) ) return new WP_Error( 'drop_tables', "--drop-tables: {$n} is not a table only {$env['name']} has, inside the scope" );
		}
		$two_way = ! $bl->exists();
		$sel = IXES_Differ::table_drops( $two_way ? [] : $bl->tables(), array_keys( $only ), $mirror, $drop );
		$plan['kept_tables'] = array_merge( $sel['kept'], $foreign );
		if ( ! $sel['drop'] ) return [];
		if ( ! in_array( 'drop_table', (array) ( $info['caps'] ?? [] ), true ) ) {
			return [ 'dropping ' . count( $sel['drop'] ) . " table(s) needs plugin 0.7.0 or newer on {$env['name']}; they stay: " . implode( ', ', array_keys( $sel['drop'] ) ) ];
		}
		$hashes = self::remote_hashes( $c, array_values( array_intersect_key( $only, $sel['drop'] ) ), (array) ( $info['caps'] ?? [] ), $algo, $extra, ! empty( $plan['bytes_hash'] ) );
		if ( is_wp_error( $hashes ) ) return $hashes;
		$warn = [];
		foreach ( $sel['drop'] as $n => $why ) {
			$pk = $only[ $n ]['pk'] ?? null;
			if ( ! isset( $hashes[ $n ] ) ) {
				$h = [];
				$r = $c->paged( '/hash/rows', [ 'table' => $n, 'algo' => $algo, 'extra' => $extra, 'limit' => self::BATCH_ROWS ] + ( ! empty( $plan['bytes_hash'] ) ? [ 'cells' => 1 ] : [] ), function ( $res ) use ( &$h, $pk ) { if ( $pk ) $h += $res['rows']; else $h = array_merge( $h, $res['rows'] ); } );
				if ( is_wp_error( $r ) ) return $r;
				$hashes[ $n ] = $h;
			}
			// this side dropped it since the baseline, but the remote wrote to it since: the remote's work wins
			if ( $why === 'baseline' ) {
				$base = $bl->rows( $n );
				$now  = $hashes[ $n ];
				if ( ! $pk ) { $base = array_values( array_unique( array_values( $base ) ) ); $now = array_values( array_unique( $now ) ); }
				if ( ! IXES_Droptable::same_rows( $now, $base, (bool) $pk ) ) { $warn[] = "{$n}: dropped here, but {$env['name']} changed it since the baseline, so it stays there"; continue; }
			}
			$plan['drop_tables'][ $n ] = [ 'why' => $why, 'pk' => $pk, 'rows' => count( $hashes[ $n ] ), 'digest' => IXES_Droptable::digest( $hashes[ $n ], (bool) $pk ) ];
		}
		return $warn;
	}

	/**
	 * Row hashes are keyed by the primary key, and JSON keys cannot carry raw bytes: two keys would collapse into one,
	 * and an insert's "no row there yet" check would miss the prod row it then overwrites. Only a key value that really
	 * is not valid UTF-8 counts ($byte_keys, from IXES_Transfer::hash_rows()): an ASCII digest in a varbinary key
	 * travels fine. A skipped table the push would have created is not created either.
	 * @return string|null the warning, when the table is skipped
	 */
	public static function byte_key_skip( array &$plan, $name, $pk, $byte_keys ) {
		if ( ! $pk || ! $byte_keys ) return null;
		$new = isset( $plan['new_tables'][ $name ] );
		unset( $plan['new_tables'][ $name ] );
		return "{$name}: primary key {$pk} holds bytes that are not valid UTF-8, which a push cannot compare row by row; skipped" . ( $new ? ', and not created there' : '' );
	}

	const BATCH_ROWS   = 5000;
	const BATCH_TABLES = 50;

	/**
	 * Remote row hashes, keyed by table name, for the tables in $tables (the remote's info rows: name, pk, rows)
	 * that it counted empty, or small enough to batch when it can ('hash_batch'). Larger tables are left out
	 * and fetched one by one, so their hashes are never all held at once.
	 * @return array|WP_Error
	 */
	/** $bytes: have the remote hash byte cells as raw bytes (see IXES_Hasher::bytes_mode()). */
	public static function remote_hashes( IXES_Client $c, array $tables, array $caps, $algo, array $extra, $bytes = false, &$byte_keys = [] ) {
		$out = []; $queue = []; $more = []; $has_pk = [];
		$batch = in_array( 'hash_batch', $caps, true );
		$cells = $bytes && in_array( IXES_Hasher::CAP, $caps, true ) ? [ 'cells' => 1 ] : [];
		foreach ( $tables as $t ) {
			if ( ! isset( $t['rows'] ) ) continue;
			$n = (string) $t['name'];
			$has_pk[ $n ] = ! empty( $t['pk'] );
			if ( (int) $t['rows'] === 0 ) $out[ $n ] = [];
			elseif ( $batch && (int) $t['rows'] <= self::BATCH_ROWS ) $queue[] = $n;
		}
		while ( $queue ) {
			$ask = array_slice( $queue, 0, self::BATCH_TABLES );
			$res = $c->post( '/hash/tables', [ 'tables' => $ask, 'algo' => $algo, 'extra' => $extra, 'limit' => self::BATCH_ROWS ] + $cells );
			if ( is_wp_error( $res ) ) return $res;
			$got = array_intersect_key( (array) ( $res['tables'] ?? [] ), array_flip( $ask ) );
			// the remote always answers at least the first table it was asked for; anything else would loop forever
			if ( ! $got ) return new WP_Error( 'hash_batch', 'the remote answered a table batch without any of its tables' );
			foreach ( $got as $n => $r ) {
				$out[ $n ] = (array) ( $r['rows'] ?? [] );
				if ( ! empty( $r['byte_keys'] ) ) $byte_keys[ $n ] = true;
				// a table with byte keys is skipped by the caller: no need for the rest of it
				if ( isset( $r['next'] ) && $r['next'] !== null && empty( $byte_keys[ $n ] ) ) $more[ $n ] = $r['next'];
			}
			$queue = array_values( array_diff( $queue, array_keys( $got ) ) );
		}
		// a table the batch cut short continues page by page from where it stopped
		foreach ( $more as $n => $from ) {
			$pk = $has_pk[ $n ];
			$r = $c->paged( '/hash/rows', [ 'table' => $n, 'algo' => $algo, 'extra' => $extra, 'limit' => self::BATCH_ROWS, 'from' => $from ] + $cells, function ( $res ) use ( &$out, &$byte_keys, $n, $pk ) {
				if ( $pk ) $out[ $n ] += $res['rows']; else $out[ $n ] = array_merge( $out[ $n ], $res['rows'] );
				if ( ! empty( $res['byte_keys'] ) ) { $byte_keys[ $n ] = true; return false; }
			} );
			if ( is_wp_error( $r ) ) return $r;
		}
		return $out;
	}

	private static function in_scope( array $manifest, IXES_Scope $scope ) {
		foreach ( array_keys( $manifest ) as $rel ) if ( ! $scope->path_in( $rel ) ) unset( $manifest[ $rel ] );
		return $manifest;
	}

	// ponytail: active_plugins baseline is read from the local option at pull time (identical to prod then). Good enough until someone edits plugins between pull and first diff.
	private static function option_from_baseline_or_local( $name, IXES_Baseline $bl ) {
		$v = $bl->meta( 'opt_' . $name );
		return $v ? (array) json_decode( $v, true ) : (array) get_option( $name, [] );
	}

	/**
	 * push --force on a first deploy: rows and files that differ are overwritten. What only the remote has stays
	 * in 'kept' (--mirror already moved it to delete) and a warning says how much, since it survives the push.
	 */
	public static function force( array $plan ) {
		$said = [];
		foreach ( $plan['tables'] as $n => &$t ) {
			$t['push'] = array_merge( $t['push'], $t['conflict'] );
			$t['kept'] = array_values( array_diff( $t['kept'], $t['conflict'] ) );
			$t['conflict'] = [];
			if ( $t['kept'] ) $said[] = number_format( count( $t['kept'] ) ) . " {$n} " . ( count( $t['kept'] ) === 1 ? 'row' : 'rows' );
		}
		unset( $t );
		$f = &$plan['files'];
		$f['kept'] = array_values( array_diff( $f['kept'], $f['conflict'] ) );
		$f['push'] = array_merge( $f['push'], $f['conflict'] ); $f['conflict'] = [];
		if ( $f['kept'] ) $said[] = number_format( count( $f['kept'] ) ) . ( count( $f['kept'] ) === 1 ? ' file' : ' files' );
		unset( $f );
		if ( $said ) $plan['warnings'][] = "{$plan['env']} keeps what only it has: " . implode( ', ', $said ) . ' (push --force --mirror deletes them)';
		return $plan;
	}

	public static function is_empty( array $plan ) {
		foreach ( $plan['tables'] as $t ) if ( $t['push'] || $t['insert'] || $t['delete'] || $t['set_insert'] || ! empty( $t['set_delete'] ) ) return false;
		return empty( $plan['files']['push'] ) && empty( $plan['files']['delete'] ) && $plan['active_plugins'] === null && empty( $plan['drop_tables'] );
	}

	public static function render_text( array $plan ) {
		$o = [];
		$o[] = sprintf( '%s  ←  local          baseline: %s%s', $plan['env'], $plan['baseline_at'] ? wp_date( 'Y-m-d H:i T', $plan['baseline_at'] ) : 'NONE (2-way)', $plan['two_way'] ? "   !! everything different would OVERWRITE {$plan['env']}" : '' );
		if ( ! empty( $plan['scope'] ) ) {
			$sc = IXES_Scope::from_array( (array) $plan['scope'], '' );
			if ( $sc->narrows() ) $o[] = '  scope: ' . $sc->label();
		}
		$o[] = 'DB';
		// without a baseline nobody knows who changed a row, only where it is: see IXES_Report::push_table()
		$two = ! empty( $plan['two_way'] );
		foreach ( $plan['tables'] as $name => $t ) {
			$n = IXES_Report::table_counts( $t );
			$o[] = $two
				? sprintf( '  %-32s local-only %-5d differs %-5d remote-only %-5d same %d', $name, $n['insert'] + $n['push'], $n['prod_wins'], $n['kept_prod'], $n['same'] )
				: sprintf( '  %-32s push %-5d insert %-5d delete %-5d remote-wins %-5d kept-remote %-5d same %d', $name, $n['push'], $n['insert'], $n['delete'], $n['prod_wins'], $n['kept_prod'], $n['same'] );
		}
		if ( $plan['active_plugins'] !== null ) $o[] = '  active_plugins  → ' . implode( ', ', $plan['active_plugins'] );
		foreach ( (array) ( $plan['options_excluded'] ?? [] ) as $name => $n ) $o[] = "  {$name}: {$n} row(s) excluded by name";
		foreach ( (array) ( $plan['active_plugins_excluded'] ?? [] ) as $p ) $o[] = "  active_plugins  {$p}: kept (excluded)";
		foreach ( (array) ( $plan['drop_tables'] ?? [] ) as $name => $d ) $o[] = sprintf( '  %-32s DROP TABLE (%d rows, %s)', $name, $d['rows'], $d['why'] );
		$o[] = 'FILES';
		$label = [ 'push' => 'push', 'delete' => 'delete', 'conflict' => $two ? 'differs' : 'remote-wins', 'kept' => $two ? 'remote-only' : 'kept-remote' ];
		foreach ( $label as $k => $lab ) {
			$by = [];
			$list = $k === 'kept' ? array_diff( $plan['files']['kept'], $plan['files']['conflict'] ) : $plan['files'][ $k ];
			foreach ( $list as $rel ) { $dir = implode( '/', array_slice( explode( '/', $rel ), 0, 2 ) ) . '/'; $by[ $dir ] = ( $by[ $dir ] ?? 0 ) + 1; }
			foreach ( $by as $dir => $n ) $o[] = sprintf( '  %-40s %s %d', $dir, $lab, $n );
		}
		$conf = [];
		foreach ( $plan['tables'] as $name => $t ) foreach ( $t['conflict'] as $pk ) $conf[] = sprintf( '  %-20s #%s  %s', $name, $pk, $plan['conflict_detail'][ $name ][ $pk ] ?? '' );
		foreach ( $plan['files']['conflict'] as $rel ) $conf[] = '  file                 ' . $rel;
		if ( $conf ) { $o[] = $two ? IXES_Report::DIFFERS_HEAD : "CONFLICTS ({$plan['env']} wins)"; $o = array_merge( $o, $conf ); }
		if ( self::is_empty( $plan ) ) $o[] = 'Nothing to push.';
		return implode( "\n", $o ) . "\n";
	}

	public static function save( array $plan, $kind = 'diff' ) {
		$dir = ixes_storage_dir() . '/plans'; wp_mkdir_p( $dir );
		$stamp = date( 'Ymd-His', $plan['created'] ?? time() );
		$path  = $dir . '/plan-' . ( $kind === 'pull' ? 'pull-' : '' ) . $plan['env'] . '-' . $stamp . '.json';
		file_put_contents( $path, json_encode( $plan ) );
		return $path;
	}
}
