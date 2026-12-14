<?php

function spl_object_storage_methods( SplObjectStorage $storage, object $key ): void {
	$storage->contains( $key );
	$storage->attach( $key );
	$storage->DETACH( $key );

	$storage->offsetExists( $key );
	$storage->offsetSet( $key, null );
	$storage->offsetUnset( $key );

	$subclass = new class() extends SplObjectStorage {};
	$subclass->attach( $key );

	$other = new class() {
		public function contains( object $key ): bool {
			return false;
		}
	};
	$other->contains( $key );
}
