<?php
namespace UserWatch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An immutable snapshot of one user event.
 *
 * Everything the notifier needs is captured here at hook time. Nothing is
 * re-read later: by the time the buffer flushes on `shutdown`, a deleted
 * user no longer exists in the database.
 */
class Event {
	public string $slug;
	public int $user_id;
	public string $user_login;
	public string $user_email;
	/** @var string[] */
	public array $old_roles;
	/** @var string[] */
	public array $new_roles;
	public int $actor_id;
	public string $occurred_at;

	public function __construct(
		string $slug,
		int $user_id,
		string $user_login,
		string $user_email,
		array $old_roles = [],
		array $new_roles = [],
		?int $actor_id = null,
		?string $occurred_at = null
	) {
		$this->slug        = $slug;
		$this->user_id     = $user_id;
		$this->user_login  = $user_login;
		$this->user_email  = $user_email;
		$this->old_roles   = array_values( $old_roles );
		$this->new_roles   = array_values( $new_roles );
		$this->actor_id    = $actor_id ?? get_current_user_id();
		$this->occurred_at = $occurred_at ?? gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * The role set this event is judged against: both sides of a change.
	 *
	 * @return string[]
	 */
	public function relevant_roles(): array {
		return array_values( array_unique( array_merge( $this->old_roles, $this->new_roles ) ) );
	}
}
