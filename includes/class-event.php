<?php
namespace TatarDev\AccountAlerts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An immutable snapshot of one user event.
 *
 * Everything the notifier needs is captured here at hook time. Nothing is
 * re-read later: by the time the buffer flushes on `shutdown`, a deleted
 * user no longer exists in the database.
 *
 * That applies to the actor as much as to the subject. An administrator who
 * deletes their own account is gone by `shutdown`, and that is precisely the
 * event whose attribution matters most, so the actor's login and email are
 * snapshotted here too. They are looked up from `actor_id` when the caller
 * does not supply them, which keeps the lookup at hook time.
 *
 * `actor_login` and `actor_email` are empty when there is no actor
 * (`actor_id` 0), and also when the actor was already gone at hook time.
 *
 * The same principle governs `spanned_roles`. An event that the notifier folded
 * several buffered events into no longer carries what happened in between, and
 * a role the account held only in the middle of a request cannot be recovered
 * from the two ends afterwards. Whoever does the folding records the union
 * here, so the description never has to reconstruct it.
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
	public string $actor_login;
	public string $actor_email;
	/**
	 * Every role that appeared on either side of any event folded into this
	 * one, in order of first appearance. Defaults to this event's own two
	 * sides, which is what it means for an event that was never folded.
	 *
	 * @var string[]
	 */
	public array $spanned_roles;
	/**
	 * Whether the two sides of this event were reconstructed rather than given.
	 *
	 * add_user_role and remove_user_role name only the role that moved, so the
	 * set it moved from has to be worked out from the roles the user holds now.
	 * WP_User::set_role() replaces those roles before it fires either action,
	 * so the reconstruction is wrong for the ones it fires on its way to
	 * set_user_role — and set_user_role, which core gives the real previous
	 * set, is the account to believe wherever both exist.
	 */
	public bool $derived;
	/**
	 * The email address the account held before an email_changed event, and
	 * empty for every other event type — nothing else reads it.
	 */
	public string $old_email;

	public function __construct(
		string $slug,
		int $user_id,
		string $user_login,
		string $user_email,
		array $old_roles = [],
		array $new_roles = [],
		?int $actor_id = null,
		?string $occurred_at = null,
		?string $actor_login = null,
		?string $actor_email = null,
		?array $spanned_roles = null,
		bool $derived = false,
		string $old_email = ''
	) {
		$this->derived   = $derived;
		$this->old_email = $old_email;

		$this->slug        = $slug;
		$this->user_id     = $user_id;
		$this->user_login  = $user_login;
		$this->user_email  = $user_email;
		$this->old_roles   = array_values( $old_roles );
		$this->new_roles   = array_values( $new_roles );
		$this->actor_id    = $actor_id ?? get_current_user_id();
		$this->occurred_at = $occurred_at ?? gmdate( 'Y-m-d H:i:s' );

		if ( null === $actor_login || null === $actor_email ) {
			$actor = $this->actor_id > 0 ? get_userdata( $this->actor_id ) : false;

			$actor_login ??= $actor ? $actor->user_login : '';
			$actor_email ??= $actor ? $actor->user_email : '';
		}

		$this->actor_login = $actor_login;
		$this->actor_email = $actor_email;

		$this->spanned_roles = null === $spanned_roles
			? $this->relevant_roles()
			: array_values( array_unique( $spanned_roles ) );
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
