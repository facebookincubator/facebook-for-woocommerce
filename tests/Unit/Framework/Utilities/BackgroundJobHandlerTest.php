<?php
/**
 * Copyright (c) Facebook, Inc. and its affiliates. All Rights Reserved
 *
 * This source code is licensed under the license found in the
 * LICENSE file in the root directory of this source tree.
 */

declare( strict_types=1 );

namespace WooCommerce\Facebook\Tests\Framework\Utilities;

use WooCommerce\Facebook\Framework\Utilities\BackgroundJobHandler;
use WooCommerce\Facebook\Tests\AbstractWPUnitTestWithOptionIsolationAndSafeFiltering;

/**
 * Unit tests for the BackgroundJobHandler class.
 *
 * Tests focus on the caching mechanism and frontend guards
 * implemented to fix performance issues with expensive database queries.
 */
class BackgroundJobHandlerTest extends AbstractWPUnitTestWithOptionIsolationAndSafeFiltering {

	/**
	 * @var TestableBackgroundJobHandler
	 */
	private $handler;

	/**
	 * Set up test environment
	 */
	public function setUp(): void {
		parent::setUp();

		// Clear any existing transients
		delete_transient( 'test_background_job_queue_empty' );
		delete_transient( 'test_background_job_sync_in_progress' );

		$this->handler = new TestableBackgroundJobHandler();
	}

	/**
	 * Clean up after tests
	 */
	public function tearDown(): void {
		// Clean up transients
		delete_transient( 'test_background_job_queue_empty' );
		delete_transient( 'test_background_job_sync_in_progress' );

		// Clean up any test jobs
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'test_background_job_%'" );

		parent::tearDown();
	}

	/**
	 * Helper to invoke protected/private methods
	 */
	private function invokeMethod( $object, $methodName, array $parameters = [] ) {
		$reflection = new \ReflectionClass( get_class( $object ) );
		$method     = $reflection->getMethod( $methodName );
		$method->setAccessible( true );

		return $method->invokeArgs( $object, $parameters );
	}

	/**
	 * Helper to get protected/private property value
	 */
	private function get_protected_property( $object, $propertyName ) {
		$reflection = new \ReflectionClass( get_class( $object ) );
		$property   = $reflection->getProperty( $propertyName );
		$property->setAccessible( true );

		return $property->getValue( $object );
	}

	// ==========================================================================
	// Tests for is_queue_empty() caching
	// ==========================================================================

	/**
	 * Test that is_queue_empty() caches its result
	 */
	public function test_is_queue_empty_caches_result() {
		// Simulate admin context
		set_current_screen( 'dashboard' );

		// First call should query the database and cache the result
		$result1 = $this->invokeMethod( $this->handler, 'is_queue_empty' );
		$this->assertTrue( $result1, 'Queue should be empty initially' );

		// Verify cache was set
		$cached = get_transient( 'test_background_job_queue_empty' );
		$this->assertEquals( 'empty', $cached, 'Cache should contain "empty"' );

		// Clean up
		set_current_screen( null );
	}

	/**
	 * Test that is_queue_empty() returns cached result on subsequent calls
	 */
	public function test_is_queue_empty_uses_cache() {
		// Simulate admin context
		set_current_screen( 'dashboard' );

		// Set cache manually
		set_transient( 'test_background_job_queue_empty', 'not_empty', 0 );

		// Call should return cached value without querying database
		$result = $this->invokeMethod( $this->handler, 'is_queue_empty' );
		$this->assertFalse( $result, 'Should return false from cached "not_empty" value' );

		// Clean up
		set_current_screen( null );
	}

	/**
	 * Test that is_queue_empty() returns true when queue is empty
	 * 
	 * Note: Testing actual frontend context is difficult in PHPUnit as is_admin()
	 * often returns true. The frontend guard is tested via integration tests.
	 */
	public function test_is_queue_empty_returns_true_when_empty() {
		// Simulate admin context 
		set_current_screen( 'dashboard' );

		// Should return true when queue is empty
		$result = $this->invokeMethod( $this->handler, 'is_queue_empty' );
		$this->assertTrue( $result, 'Should return true when queue is empty' );

		// Cache should be set
		$cached = get_transient( 'test_background_job_queue_empty' );
		$this->assertNotFalse( $cached, 'Cache should be set after query' );

		// Clean up
		set_current_screen( null );
	}

	/**
	 * Test that is_queue_empty() runs query in admin context
	 */
	public function test_is_queue_empty_runs_query_in_admin() {
		// Simulate admin context
		set_current_screen( 'dashboard' );

		// First call should query and cache
		$result = $this->invokeMethod( $this->handler, 'is_queue_empty' );
		$this->assertTrue( $result );

		// Cache should be set
		$cached = get_transient( 'test_background_job_queue_empty' );
		$this->assertNotFalse( $cached, 'Cache should be set in admin context' );

		// Clean up
		set_current_screen( null );
	}

	// ==========================================================================
	// Tests for get_jobs() caching
	// ==========================================================================

	/**
	 * Test that get_jobs() returns null on frontend requests
	 */
	public function test_get_jobs_returns_null_on_frontend() {
		// Ensure we're not in admin context
		set_current_screen( null );

		$jobs = $this->handler->get_jobs( [ 'status' => 'processing' ] );
		$this->assertNull( $jobs, 'Should return null on frontend' );
	}

	/**
	 * Test that get_jobs() returns null when no jobs exist in admin context
	 * 
	 * Note: get_jobs() does NOT have caching - caching is implemented at the
	 * higher level in is_sync_in_progress() in Sync.php. The get_jobs() method
	 * only has a frontend guard.
	 */
	public function test_get_jobs_returns_null_when_no_jobs_in_admin() {
		// Simulate admin context
		set_current_screen( 'dashboard' );

		// Call get_jobs with status=processing
		$jobs = $this->handler->get_jobs( [ 'status' => 'processing' ] );
		$this->assertNull( $jobs, 'Should return null when no processing jobs' );

		// Clean up
		set_current_screen( null );
	}

	/**
	 * Test that get_jobs() queries database in admin context (no caching in get_jobs)
	 * 
	 * Caching for sync status is handled by is_sync_in_progress() in Sync.php,
	 * not by get_jobs() directly.
	 */
	public function test_get_jobs_queries_database_in_admin() {
		// Simulate admin context
		set_current_screen( 'dashboard' );

		// Call get_jobs - should query database directly
		$jobs = $this->handler->get_jobs( [ 'status' => 'processing' ] );
		
		// No jobs exist, should return null
		$this->assertNull( $jobs, 'Should return null when no jobs exist' );

		// Clean up
		set_current_screen( null );
	}

	/**
	 * Test that get_jobs() returns jobs when they exist
	 */
	public function test_get_jobs_returns_jobs_when_they_exist() {
		// Simulate admin context
		set_current_screen( 'dashboard' );

		// Create a test job
		$job = $this->handler->create_job( [
			'test_data' => 'value',
		] );
		$this->assertNotNull( $job, 'Job should be created' );

		// get_jobs should find it (queued status by default)
		$jobs = $this->handler->get_jobs( [ 'status' => 'queued' ] );
		$this->assertNotNull( $jobs, 'Should return jobs when they exist' );
		$this->assertIsArray( $jobs, 'Should return array' );
		$this->assertNotEmpty( $jobs, 'Should return non-empty array' );

		// Clean up
		set_current_screen( null );
	}

	// ==========================================================================
	// Tests for cache invalidation
	// ==========================================================================

	/**
	 * Test that creating a job invalidates the cache
	 */
	public function test_create_job_invalidates_cache() {
		// Simulate admin context
		set_current_screen( 'dashboard' );

		// Set cache
		set_transient( 'test_background_job_queue_empty', 'empty', 0 );
		set_transient( 'test_background_job_sync_in_progress', 'no_jobs', 0 );

		// Create a job
		$job = $this->handler->create_job( [ 'data' => [ 'test' ] ] );
		$this->assertNotNull( $job, 'Job should be created' );

		// Cache should be invalidated
		$queue_cache = get_transient( 'test_background_job_queue_empty' );
		$sync_cache  = get_transient( 'test_background_job_sync_in_progress' );

		$this->assertFalse( $queue_cache, 'Queue cache should be invalidated after job creation' );
		$this->assertFalse( $sync_cache, 'Sync cache should be invalidated after job creation' );

		// Clean up
		set_current_screen( null );
	}

	/**
	 * Test that completing a job invalidates the cache
	 */
	public function test_complete_job_invalidates_cache() {
		// Simulate admin context
		set_current_screen( 'dashboard' );

		// Create a job first
		$job = $this->handler->create_job( [ 'data' => [ 'test' ] ] );

		// Set cache
		set_transient( 'test_background_job_queue_empty', 'not_empty', 0 );
		set_transient( 'test_background_job_sync_in_progress', 'has_jobs', 0 );

		// Complete the job
		$completed_job = $this->handler->complete_job( $job );
		$this->assertNotFalse( $completed_job, 'Job should be completed' );
		$this->assertEquals( 'completed', $completed_job->status, 'Job status should be completed' );

		// Cache should be invalidated
		$queue_cache = get_transient( 'test_background_job_queue_empty' );
		$sync_cache  = get_transient( 'test_background_job_sync_in_progress' );

		$this->assertFalse( $queue_cache, 'Queue cache should be invalidated after job completion' );
		$this->assertFalse( $sync_cache, 'Sync cache should be invalidated after job completion' );

		// Clean up
		set_current_screen( null );
	}

	/**
	 * Test that failing a job invalidates the cache
	 */
	public function test_fail_job_invalidates_cache() {
		// Simulate admin context
		set_current_screen( 'dashboard' );

		// Create a job first
		$job = $this->handler->create_job( [ 'data' => [ 'test' ] ] );

		// Set cache
		set_transient( 'test_background_job_queue_empty', 'not_empty', 0 );
		set_transient( 'test_background_job_sync_in_progress', 'has_jobs', 0 );

		// Fail the job
		$failed_job = $this->handler->fail_job( $job, 'Test failure reason' );
		$this->assertNotFalse( $failed_job, 'Job should be failed' );
		$this->assertEquals( 'failed', $failed_job->status, 'Job status should be failed' );

		// Cache should be invalidated
		$queue_cache = get_transient( 'test_background_job_queue_empty' );
		$sync_cache  = get_transient( 'test_background_job_sync_in_progress' );

		$this->assertFalse( $queue_cache, 'Queue cache should be invalidated after job failure' );
		$this->assertFalse( $sync_cache, 'Sync cache should be invalidated after job failure' );

		// Clean up
		set_current_screen( null );
	}

	/**
	 * Test that deleting a job invalidates the cache
	 */
	public function test_delete_job_invalidates_cache() {
		// Simulate admin context
		set_current_screen( 'dashboard' );

		// Create a job first
		$job = $this->handler->create_job( [ 'data' => [ 'test' ] ] );

		// Set cache
		set_transient( 'test_background_job_queue_empty', 'not_empty', 0 );
		set_transient( 'test_background_job_sync_in_progress', 'has_jobs', 0 );

		// Delete the job
		$this->handler->delete_job( $job );

		// Cache should be invalidated
		$queue_cache = get_transient( 'test_background_job_queue_empty' );
		$sync_cache  = get_transient( 'test_background_job_sync_in_progress' );

		$this->assertFalse( $queue_cache, 'Queue cache should be invalidated after job deletion' );
		$this->assertFalse( $sync_cache, 'Sync cache should be invalidated after job deletion' );

		// Clean up
		set_current_screen( null );
	}

	/**
	 * Test that update_job with invalidate_cache=true invalidates the cache
	 */
	public function test_update_job_with_invalidate_flag_invalidates_cache() {
		// Simulate admin context
		set_current_screen( 'dashboard' );

		// Create a job first
		$job = $this->handler->create_job( [ 'data' => [ 'test' ] ] );

		// Set cache
		set_transient( 'test_background_job_queue_empty', 'not_empty', 0 );
		set_transient( 'test_background_job_sync_in_progress', 'has_jobs', 0 );

		// Update job with cache invalidation
		$job->status = 'processing';
		$updated_job = $this->handler->update_job( $job, true );
		$this->assertNotFalse( $updated_job, 'Job should be updated' );

		// Cache should be invalidated
		$queue_cache = get_transient( 'test_background_job_queue_empty' );
		$sync_cache  = get_transient( 'test_background_job_sync_in_progress' );

		$this->assertFalse( $queue_cache, 'Queue cache should be invalidated when update_job called with true' );
		$this->assertFalse( $sync_cache, 'Sync cache should be invalidated when update_job called with true' );

		// Clean up
		set_current_screen( null );
	}

	/**
	 * Test that update_job without invalidate_cache flag does NOT invalidate cache
	 */
	public function test_update_job_without_invalidate_flag_keeps_cache() {
		// Simulate admin context
		set_current_screen( 'dashboard' );

		// Create a job first
		$job = $this->handler->create_job( [ 'data' => [ 'test' ] ] );

		// Set cache after job creation
		set_transient( 'test_background_job_queue_empty', 'not_empty', 0 );
		set_transient( 'test_background_job_sync_in_progress', 'has_jobs', 0 );

		// Update job WITHOUT cache invalidation (default behavior for progress updates)
		$job->progress = 50;
		$updated_job   = $this->handler->update_job( $job ); // Default is false
		$this->assertNotFalse( $updated_job, 'Job should be updated' );

		// Cache should NOT be invalidated
		$queue_cache = get_transient( 'test_background_job_queue_empty' );
		$sync_cache  = get_transient( 'test_background_job_sync_in_progress' );

		$this->assertEquals( 'not_empty', $queue_cache, 'Queue cache should NOT be invalidated for progress updates' );
		$this->assertEquals( 'has_jobs', $sync_cache, 'Sync cache should NOT be invalidated for progress updates' );

		// Clean up
		set_current_screen( null );
	}

	// ==========================================================================
	// Tests for invalidate_queue_cache() method
	// ==========================================================================

	/**
	 * Test that invalidate_queue_cache() clears both transients
	 */
	public function test_invalidate_queue_cache_clears_both_transients() {
		// Set both caches
		set_transient( 'test_background_job_queue_empty', 'empty', 0 );
		set_transient( 'test_background_job_sync_in_progress', 'no_jobs', 0 );

		// Call invalidate
		$this->invokeMethod( $this->handler, 'invalidate_queue_cache' );

		// Both should be cleared
		$queue_cache = get_transient( 'test_background_job_queue_empty' );
		$sync_cache  = get_transient( 'test_background_job_sync_in_progress' );

		$this->assertFalse( $queue_cache, 'Queue cache should be cleared' );
		$this->assertFalse( $sync_cache, 'Sync cache should be cleared' );
	}

	// ==========================================================================
	// Tests for job lifecycle with actual database operations
	// ==========================================================================

	/**
	 * Test full job lifecycle with caching
	 */
	public function test_full_job_lifecycle_with_caching() {
		// Simulate admin context
		set_current_screen( 'dashboard' );

		// Initially queue should be empty
		$is_empty = $this->invokeMethod( $this->handler, 'is_queue_empty' );
		$this->assertTrue( $is_empty, 'Queue should be empty initially' );

		// Create a job
		$job = $this->handler->create_job( [ 'data' => [ 'item1', 'item2' ] ] );
		$this->assertNotNull( $job );
		$this->assertEquals( 'queued', $job->status );

		// Queue should no longer be empty (cache was invalidated, so this queries DB)
		$is_empty = $this->invokeMethod( $this->handler, 'is_queue_empty' );
		$this->assertFalse( $is_empty, 'Queue should not be empty after creating job' );

		// Get jobs should find the queued job
		$jobs = $this->handler->get_jobs( [ 'status' => 'queued' ] );
		$this->assertNotNull( $jobs );
		$this->assertCount( 1, $jobs );

		// Complete the job
		$completed = $this->handler->complete_job( $job );
		$this->assertEquals( 'completed', $completed->status );

		// Queue should be empty again (completed jobs don't count)
		$is_empty = $this->invokeMethod( $this->handler, 'is_queue_empty' );
		$this->assertTrue( $is_empty, 'Queue should be empty after job completion' );

		// Clean up
		set_current_screen( null );
	}

	/**
	 * Test that cache keys are unique per handler identifier
	 */
	public function test_cache_keys_use_handler_identifier() {
		$queue_key = $this->get_protected_property( $this->handler, 'queue_empty_cache_key' );
		$sync_key  = $this->get_protected_property( $this->handler, 'sync_in_progress_cache_key' );

		$this->assertEquals( 'test_background_job_queue_empty', $queue_key );
		$this->assertEquals( 'test_background_job_sync_in_progress', $sync_key );
	}

	// ==========================================================================
	// Tests for the process lock
	// ==========================================================================

	/**
	 * Reads the lock row straight from the database.
	 */
	private function get_lock_row_value() {
		global $wpdb;

		return $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'test_background_job_process_lock'" );
	}

	/**
	 * Writes the lock row as another process would.
	 */
	private function insert_lock_row( string $value ) {
		global $wpdb;

		$wpdb->insert(
			$wpdb->options,
			[
				'option_name'  => 'test_background_job_process_lock',
				'option_value' => $value,
				'autoload'     => 'no',
			]
		);
	}

	/**
	 * Test that a free lock is acquired and the process is reported as running
	 */
	public function test_lock_process_acquires_free_lock() {
		$this->assertTrue( $this->invokeMethod( $this->handler, 'lock_process' ) );
		$this->assertNotNull( $this->get_lock_row_value() );
		$this->assertTrue( $this->invokeMethod( new TestableBackgroundJobHandler(), 'is_process_running' ) );
	}

	/**
	 * Test that only one of several processes acquires the lock
	 */
	public function test_lock_process_fails_while_another_process_holds_lock() {
		$this->assertTrue( $this->invokeMethod( $this->handler, 'lock_process' ) );

		$other = new TestableBackgroundJobHandler();

		$this->assertFalse( $this->invokeMethod( $other, 'lock_process' ) );
		$this->assertSame( '', $this->get_protected_property( $other, 'lock_value' ) );
	}

	/**
	 * Test that a lock left behind by a dead process is taken over once expired
	 */
	public function test_lock_process_takes_over_expired_lock() {
		$this->insert_lock_row( 'dead-process|' . ( time() - 1 ) );

		$this->assertFalse( $this->invokeMethod( $this->handler, 'is_process_running' ) );
		$this->assertTrue( $this->invokeMethod( $this->handler, 'lock_process' ) );
		$this->assertSame( $this->get_protected_property( $this->handler, 'lock_value' ), $this->get_lock_row_value() );
	}

	/**
	 * Test that an unexpired lock held by another process is not taken over
	 */
	public function test_lock_process_does_not_take_over_unexpired_lock() {
		$other_lock = 'other-process|' . ( time() + 60 );
		$this->insert_lock_row( $other_lock );

		$this->assertTrue( $this->invokeMethod( $this->handler, 'is_process_running' ) );
		$this->assertFalse( $this->invokeMethod( $this->handler, 'lock_process' ) );
		$this->assertSame( $other_lock, $this->get_lock_row_value() );
	}

	/**
	 * Test that the lock duration filter sets the lock expiry
	 */
	public function test_lock_process_uses_lock_duration_filter() {
		$this->add_filter_with_safe_teardown(
			'test_background_job_queue_lock_time',
			function () {
				return 300;
			}
		);

		$this->invokeMethod( $this->handler, 'lock_process' );

		$parts = explode( '|', $this->get_lock_row_value() );
		$this->assertEqualsWithDelta( time() + 300, (int) $parts[1], 2 );
	}

	/**
	 * Test that a process releases its own lock
	 */
	public function test_unlock_process_releases_own_lock() {
		$this->invokeMethod( $this->handler, 'lock_process' );
		$this->invokeMethod( $this->handler, 'unlock_process' );

		$this->assertNull( $this->get_lock_row_value() );
		$this->assertFalse( $this->invokeMethod( $this->handler, 'is_process_running' ) );
	}

	/**
	 * Test that a process that outlived its lock can't release the lock of the process that took it over
	 */
	public function test_unlock_process_keeps_lock_taken_over_by_another_process() {
		global $wpdb;

		$other_lock = 'other-process|' . ( time() + 60 );
		$this->invokeMethod( $this->handler, 'lock_process' );
		$wpdb->update( $wpdb->options, [ 'option_value' => $other_lock ], [ 'option_name' => 'test_background_job_process_lock' ] );

		$this->invokeMethod( $this->handler, 'unlock_process' );

		$this->assertSame( $other_lock, $this->get_lock_row_value() );
	}

	/**
	 * Test that a process that never acquired the lock doesn't release it
	 */
	public function test_unlock_process_without_lock_keeps_lock() {
		$this->insert_lock_row( 'other-process|' . ( time() + 60 ) );

		$this->invokeMethod( $this->handler, 'unlock_process' );

		$this->assertNotNull( $this->get_lock_row_value() );
	}

	/**
	 * Test that dispatch() skips the loopback request while another process holds the lock
	 */
	public function test_dispatch_skips_loopback_request_while_process_running() {
		$requests = 0;
		$this->add_filter_with_safe_teardown(
			'pre_http_request',
			function () use ( &$requests ) {
				++$requests;
				return [ 'response' => [ 'code' => 200 ] ];
			}
		);
		// the test handler skips the constructor that registers the cron interval
		$this->add_filter_with_safe_teardown( 'cron_schedules', [ $this->handler, 'schedule_cron_healthcheck' ] );
		$this->insert_lock_row( 'other-process|' . ( time() + 60 ) );

		$result = $this->handler->dispatch();

		$this->assertWPError( $result );
		$this->assertSame( 0, $requests );
		$this->assertNotFalse( wp_next_scheduled( 'test_background_job_cron' ), 'The cron healthcheck should still be scheduled' );

		wp_clear_scheduled_hook( 'test_background_job_cron' );
	}

	/**
	 * Test that dispatch() sends the loopback request when no process holds the lock
	 */
	public function test_dispatch_sends_loopback_request_when_no_process_running() {
		$requests = 0;
		$this->add_filter_with_safe_teardown(
			'pre_http_request',
			function () use ( &$requests ) {
				++$requests;
				return [ 'response' => [ 'code' => 200 ] ];
			}
		);
		$this->insert_lock_row( 'dead-process|' . ( time() - 1 ) );

		$this->handler->dispatch();

		$this->assertSame( 1, $requests );

		wp_clear_scheduled_hook( 'test_background_job_cron' );
	}

	// ==========================================================================
	// Tests for request authentication and the legacy grace period
	// ==========================================================================

	/**
	 * Runs maybe_handle() and returns the message it died with.
	 */
	private function run_maybe_handle(): string {
		try {
			$this->handler->maybe_handle();
		} catch ( \WPDieException $e ) {
			return $e->getMessage();
		}

		$this->fail( 'maybe_handle() should always die' );
	}

	/**
	 * Records loopback requests instead of sending them, and returns the counter.
	 */
	private function &count_loopback_requests(): array {
		$requests = [];
		$this->add_filter_with_safe_teardown(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( &$requests ) {
				$requests[] = $url;
				return [ 'response' => [ 'code' => 200 ] ];
			},
			10,
			3
		);
		// the test handler skips the constructor that registers the cron interval
		$this->add_filter_with_safe_teardown( 'cron_schedules', [ $this->handler, 'schedule_cron_healthcheck' ] );

		return $requests;
	}

	/**
	 * Test that a request without a valid token or legacy nonce is rejected
	 */
	public function test_maybe_handle_rejects_request_without_valid_token() {
		$_REQUEST['token'] = 'not-a-token';

		$this->assertSame( '-1', $this->run_maybe_handle() );

		unset( $_REQUEST['token'] );
	}

	/**
	 * Test that a request dispatched by the previous version only dispatches a token-authenticated request
	 */
	public function test_maybe_handle_redispatches_legacy_request_during_grace_period() {
		set_current_screen( 'dashboard' );
		$requests = &$this->count_loopback_requests();
		$job      = $this->handler->create_job( [ 'data' => [ 'item' ] ] );
		wp_set_current_user( 0 );
		$_REQUEST['nonce'] = wp_create_nonce( 'test_background_job' );

		$this->assertSame( '', $this->run_maybe_handle() );

		$this->assertCount( 1, $requests );
		$this->assertStringContainsString( 'token=', $requests[0] );
		$this->assertSame( 'queued', $this->handler->get_job( $job->id )->status, 'The legacy request should not process the queue' );

		unset( $_REQUEST['nonce'] );
		wp_clear_scheduled_hook( 'test_background_job_cron' );
		set_current_screen( null );
	}

	/**
	 * Test that a request dispatched by the previous version is rejected after the grace period
	 */
	public function test_maybe_handle_rejects_legacy_request_after_grace_period() {
		$requests = &$this->count_loopback_requests();
		$this->mock_set_option( 'test_background_job_token_auth_since', time() - HOUR_IN_SECONDS - 1 );
		$this->handler->create_job( [ 'data' => [ 'item' ] ] );
		wp_set_current_user( 0 );
		$_REQUEST['nonce'] = wp_create_nonce( 'test_background_job' );

		$this->assertSame( '-1', $this->run_maybe_handle() );
		$this->assertCount( 0, $requests );

		unset( $_REQUEST['nonce'] );
	}

	/**
	 * Test that an invalid legacy nonce is rejected during the grace period
	 */
	public function test_maybe_handle_rejects_invalid_legacy_nonce() {
		$requests          = &$this->count_loopback_requests();
		$_REQUEST['nonce'] = 'not-a-nonce';

		$this->assertSame( '-1', $this->run_maybe_handle() );
		$this->assertCount( 0, $requests );

		unset( $_REQUEST['nonce'] );
	}

	/**
	 * Test that the lock of a process running the previous version is honored during the grace period only
	 */
	public function test_legacy_lock_is_honored_during_grace_period_only() {
		set_transient( 'test_background_job_process_lock', microtime(), 60 );

		$this->assertTrue( $this->invokeMethod( $this->handler, 'is_process_running' ) );
		$this->assertFalse( $this->invokeMethod( $this->handler, 'lock_process' ) );

		$this->mock_set_option( 'test_background_job_token_auth_since', time() - HOUR_IN_SECONDS - 1 );

		$this->assertFalse( $this->invokeMethod( $this->handler, 'is_process_running' ) );
		$this->assertTrue( $this->invokeMethod( $this->handler, 'lock_process' ) );

		delete_transient( 'test_background_job_process_lock' );
	}

	/**
	 * Test that the grace period starts the first time it is checked
	 */
	public function test_legacy_grace_period_starts_when_first_checked() {
		delete_option( 'test_background_job_token_auth_since' );

		$this->assertTrue( $this->invokeMethod( $this->handler, 'is_legacy_grace_period' ) );
		$this->assertEqualsWithDelta( time(), (int) get_option( 'test_background_job_token_auth_since' ), 2 );
	}

	// ==========================================================================
	// Tests for delete_jobs_by_status()
	// ==========================================================================

	/**
	 * Test that only jobs with the given status are deleted, oldest first, up to the limit
	 */
	public function test_delete_jobs_by_status_deletes_oldest_jobs_with_status_up_to_limit() {
		$completed = [];
		for ( $i = 0; $i < 3; $i++ ) {
			$completed[] = $this->handler->complete_job( $this->handler->create_job( [ 'data' => [ $i ] ] ) );
		}
		$queued = $this->handler->create_job( [ 'data' => [ 'queued' ] ] );

		$deleted = $this->invokeMethod( $this->handler, 'delete_jobs_by_status', [ 'completed', 2 ] );

		$this->assertSame( 2, $deleted );
		$this->assertNull( $this->handler->get_job( $completed[0]->id ) );
		$this->assertNull( $this->handler->get_job( $completed[1]->id ) );
		$this->assertNotNull( $this->handler->get_job( $completed[2]->id ) );
		$this->assertNotNull( $this->handler->get_job( $queued->id ) );
	}
}

/**
 * Testable implementation of BackgroundJobHandler for unit testing
 */
class TestableBackgroundJobHandler extends BackgroundJobHandler {

	protected $prefix = 'test';
	protected $action = 'background_job';

	/**
	 * Constructor - skip parent hooks for testing
	 */
	public function __construct() {
		$this->identifier                 = $this->prefix . '_' . $this->action;
		$this->cron_hook_identifier       = $this->identifier . '_cron';
		$this->cron_interval_identifier   = $this->identifier . '_cron_interval';
		$this->queue_empty_cache_key      = $this->identifier . '_queue_empty';
		$this->sync_in_progress_cache_key = $this->identifier . '_sync_in_progress';
		// Don't call parent constructor to avoid adding hooks during tests
	}

	/**
	 * Required abstract method implementation
	 */
	protected function process_item( $item, $job ) {
		// No-op for testing
		return $item;
	}

	/**
	 * Override is_process_request to control in tests.
	 *
	 * In the actual BackgroundJobHandler, this method checks if the current request
	 * is a background processing request by checking if $_REQUEST['action'] matches
	 * the handler's identifier. For unit tests, we return false to simulate
	 * non-background-process requests.
	 */
	protected function is_process_request() {
		return false;
	}
}


/**
 * Unit tests for the is_process_request() method behavior.
 *
 * Note: The actual is_process_request() method checks $_REQUEST['action']
 * which is difficult to test in PHPUnit without modifying superglobals.
 * These tests verify the method exists and the logic is correct.
 */
class IsProcessRequestTest extends AbstractWPUnitTestWithOptionIsolationAndSafeFiltering {

	/**
	 * Test that is_process_request returns false when no action is set
	 */
	public function test_is_process_request_returns_false_when_no_action() {
		// Ensure $_REQUEST['action'] is not set
		unset( $_REQUEST['action'] );

		$handler = new TestableBackgroundJobHandlerForProcessRequest();
		$result  = $this->invokeMethod( $handler, 'is_process_request' );

		$this->assertFalse( $result, 'Should return false when no action is set' );
	}

	/**
	 * Test that is_process_request returns false when action doesn't match
	 */
	public function test_is_process_request_returns_false_when_action_mismatch() {
		$_REQUEST['action'] = 'some_other_action';

		$handler = new TestableBackgroundJobHandlerForProcessRequest();
		$result  = $this->invokeMethod( $handler, 'is_process_request' );

		$this->assertFalse( $result, 'Should return false when action does not match identifier' );

		// Clean up
		unset( $_REQUEST['action'] );
	}

	/**
	 * Test that is_process_request returns true when action matches identifier
	 */
	public function test_is_process_request_returns_true_when_action_matches() {
		$handler            = new TestableBackgroundJobHandlerForProcessRequest();
		$_REQUEST['action'] = 'test_background_job'; // Matches the handler's identifier

		$result = $this->invokeMethod( $handler, 'is_process_request' );

		$this->assertTrue( $result, 'Should return true when action matches identifier' );

		// Clean up
		unset( $_REQUEST['action'] );
	}

	/**
	 * Helper to invoke protected/private methods
	 */
	private function invokeMethod( $object, $methodName, array $parameters = [] ) {
		$reflection = new \ReflectionClass( get_class( $object ) );
		$method     = $reflection->getMethod( $methodName );
		$method->setAccessible( true );

		return $method->invokeArgs( $object, $parameters );
	}
}

/**
 * Testable implementation that uses the real is_process_request() method
 */
class TestableBackgroundJobHandlerForProcessRequest extends BackgroundJobHandler {

	protected $prefix = 'test';
	protected $action = 'background_job';

	/**
	 * Constructor - skip parent hooks for testing
	 */
	public function __construct() {
		$this->identifier                 = $this->prefix . '_' . $this->action;
		$this->cron_hook_identifier       = $this->identifier . '_cron';
		$this->cron_interval_identifier   = $this->identifier . '_cron_interval';
		$this->queue_empty_cache_key      = $this->identifier . '_queue_empty';
		$this->sync_in_progress_cache_key = $this->identifier . '_sync_in_progress';
	}

	/**
	 * Required abstract method implementation
	 */
	protected function process_item( $item, $job ) {
		return $item;
	}

	// Note: We DON'T override is_process_request() here to test the real implementation
}


