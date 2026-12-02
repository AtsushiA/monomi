<?php
/**
 * Integration: two analyses running at once do not overwrite each other's jobs or results.
 *
 * Another request is simulated by writing the option straight to the database while this
 * request's object cache still holds the older value, which is what a slice of 20 seconds sees.
 *
 * @package MT8\Monomi
 */

use MT8\Monomi\Evidence\Job_Runner;
use MT8\Monomi\Store;

class ConcurrentJobsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( Job_Runner::OPTION );
		delete_option( Store::OPTION_SCORES );
	}

	/**
	 * Writes an option as another request would: in the database only, not in this request's cache.
	 *
	 * @param string $option Option.
	 * @param array  $value  Value.
	 * @return void
	 */
	private function write_from_another_request( $option, array $value ) {
		global $wpdb;
		$cached = wp_cache_get( $option, 'options' );
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $value ) ), array( 'option_name' => $option ) );
		if ( false !== $cached ) {
			wp_cache_set( $option, $cached, 'options' );
		}
	}

	public function test_saving_one_job_keeps_what_another_request_saved_for_another_job() {
		$runner = new Job_Runner();
		$a      = $runner->create( 'plugin-a', array( 'code.fetch', 'code.diff' ) );
		$b      = $runner->create( 'plugin-b', array( 'code.fetch', 'code.diff' ) );
		get_option( Job_Runner::OPTION ); // This request's cache now holds both jobs without working data.

		// Another request finishes plugin-b's first step and records its working file.
		$jobs                                      = get_option( Job_Runner::OPTION );
		$jobs[ $b['id'] ]['step']                  = 1;
		$jobs[ $b['id'] ]['data']['code_work']     = '/tmp/monomi-work-abc.tmp';
		$this->write_from_another_request( Job_Runner::OPTION, $jobs );

		// This request saves plugin-a.
		$a['step'] = 1;
		$runner->save( $a );

		$b_now = $runner->get( $b['id'] );
		$this->assertSame( 1, $b_now['step'] );
		$this->assertSame( '/tmp/monomi-work-abc.tmp', $b_now['data']['code_work'], 'The other job keeps its working data.' );
		$this->assertSame( 1, $runner->get( $a['id'] )['step'] );
	}

	public function test_creating_a_job_keeps_jobs_created_by_another_request() {
		$runner = new Job_Runner();
		$a      = $runner->create( 'plugin-a', array( 'forum' ) );
		$jobs   = get_option( Job_Runner::OPTION );

		$other                    = $a;
		$other['id']              = 'otherrequestjob1';
		$other['slug']            = 'plugin-b';
		$jobs[ $other['id'] ]     = $other;
		$this->write_from_another_request( Job_Runner::OPTION, $jobs );

		$c = $runner->create( 'plugin-c', array( 'forum' ) );

		$this->assertNotNull( $runner->get( $a['id'] ) );
		$this->assertNotNull( $runner->get( 'otherrequestjob1' ), 'A job created by another request is not dropped.' );
		$this->assertNotNull( $runner->get( $c['id'] ) );
	}

	public function test_storing_a_result_keeps_results_stored_by_another_request() {
		$store = new Store();
		$store->put( 'plugin-a', array( 'score' => 10 ) );
		get_option( Store::OPTION_SCORES );

		$all             = get_option( Store::OPTION_SCORES );
		$all['plugin-b'] = array(
			'latest'  => array( 'score' => 20 ),
			'history' => array(),
		);
		$this->write_from_another_request( Store::OPTION_SCORES, $all );

		$store->put( 'plugin-c', array( 'score' => 30 ) );

		wp_cache_delete( Store::OPTION_SCORES, 'options' );
		$this->assertSame( array( 'plugin-a', 'plugin-b', 'plugin-c' ), array_keys( $store->all() ) );
	}
}
