<?php
use UserWatch\Event;
use UserWatch\Matcher;

class MatcherTest extends WP_UnitTestCase {
	private function event( array $old_roles, array $new_roles ): Event {
		return new Event( 'role_changed', 7, 'jo', 'jo@example.com', $old_roles, $new_roles );
	}

	public function test_disabled_event_never_matches(): void {
		$config = [ 'enabled' => false, 'roles' => [ 'administrator' ], 'caps' => [] ];

		$this->assertFalse( Matcher::matches( $this->event( [], [ 'administrator' ] ), $config ) );
	}

	public function test_matches_when_the_new_role_is_watched(): void {
		$config = [ 'enabled' => true, 'roles' => [ 'administrator' ], 'caps' => [] ];

		$this->assertTrue( Matcher::matches( $this->event( [ 'subscriber' ], [ 'administrator' ] ), $config ) );
	}

	public function test_matches_when_the_old_role_is_watched(): void {
		$config = [ 'enabled' => true, 'roles' => [ 'administrator' ], 'caps' => [] ];

		$this->assertTrue( Matcher::matches( $this->event( [ 'administrator' ], [ 'subscriber' ] ), $config ) );
	}

	public function test_does_not_match_when_neither_side_is_watched(): void {
		$config = [ 'enabled' => true, 'roles' => [ 'administrator' ], 'caps' => [] ];

		$this->assertFalse( Matcher::matches( $this->event( [ 'subscriber' ], [ 'editor' ] ), $config ) );
	}

	public function test_empty_role_and_cap_lists_match_every_user(): void {
		$config = [ 'enabled' => true, 'roles' => [], 'caps' => [] ];

		$this->assertTrue( Matcher::matches( $this->event( [ 'subscriber' ], [ 'subscriber' ] ), $config ) );
	}

	public function test_matches_a_custom_role_by_capability(): void {
		add_role( 'uw_custom_boss', 'Custom Boss', [ 'read' => true, 'manage_options' => true ] );

		$config = [ 'enabled' => true, 'roles' => [], 'caps' => [ 'manage_options' ] ];

		$this->assertTrue( Matcher::matches( $this->event( [], [ 'uw_custom_boss' ] ), $config ) );

		remove_role( 'uw_custom_boss' );
	}

	public function test_capability_that_the_role_does_not_grant_does_not_match(): void {
		$config = [ 'enabled' => true, 'roles' => [], 'caps' => [ 'manage_options' ] ];

		$this->assertFalse( Matcher::matches( $this->event( [], [ 'subscriber' ] ), $config ) );
	}

	public function test_capabilities_explicitly_set_to_false_do_not_count_as_granted(): void {
		add_role( 'uw_denied', 'Denied', [ 'read' => true, 'manage_options' => false ] );

		$config = [ 'enabled' => true, 'roles' => [], 'caps' => [ 'manage_options' ] ];

		$this->assertFalse( Matcher::matches( $this->event( [], [ 'uw_denied' ] ), $config ) );

		remove_role( 'uw_denied' );
	}

	public function test_unknown_role_slug_is_ignored_without_error(): void {
		$config = [ 'enabled' => true, 'roles' => [], 'caps' => [ 'manage_options' ] ];

		$this->assertFalse( Matcher::matches( $this->event( [], [ 'role_that_was_deleted' ] ), $config ) );
	}

	public function test_relevant_roles_is_the_deduped_union_of_both_sides(): void {
		$event = $this->event( [ 'editor', 'subscriber' ], [ 'subscriber' ] );

		$this->assertSame( [ 'editor', 'subscriber' ], $event->relevant_roles() );
	}
}
