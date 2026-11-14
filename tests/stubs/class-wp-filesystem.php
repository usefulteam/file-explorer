<?php
/**
 * Minimal stand-ins for WP core `WP_Filesystem_Base` and `WP_Filesystem_Direct`.
 *
 * The method signatures and parameter names match WordPress 6.8 (the service calls them with
 * named arguments), and each method body mirrors `WP_Filesystem_Direct`'s native-PHP behaviour,
 * including its quirks (e.g. `copy()` does not copy directories, `mkdir()` is not recursive).
 * Do not "fix" those quirks here: tests must see what production sees.
 *
 * No `strict_types` on purpose: WordPress core runs in coercive mode.
 */

if ( ! class_exists( 'WP_Filesystem_Base' ) ) {
	abstract class WP_Filesystem_Base {
		/** @var string */
		public $method = '';

		/** @var WP_Error|null */
		public $errors = null;

		/**
		 * Copy of WP core `WP_Filesystem_Base::gethchmod()`: *nix representation of permissions.
		 */
		public function gethchmod( $file ) {
			$perms = intval( $this->getchmod( $file ), 8 );

			if ( ( $perms & 0xC000 ) === 0xC000 ) { // Socket.
				$info = 's';
			} elseif ( ( $perms & 0xA000 ) === 0xA000 ) { // Symbolic Link.
				$info = 'l';
			} elseif ( ( $perms & 0x8000 ) === 0x8000 ) { // Regular.
				$info = '-';
			} elseif ( ( $perms & 0x6000 ) === 0x6000 ) { // Block special.
				$info = 'b';
			} elseif ( ( $perms & 0x4000 ) === 0x4000 ) { // Directory.
				$info = 'd';
			} elseif ( ( $perms & 0x2000 ) === 0x2000 ) { // Character special.
				$info = 'c';
			} elseif ( ( $perms & 0x1000 ) === 0x1000 ) { // FIFO pipe.
				$info = 'p';
			} else { // Unknown.
				$info = 'u';
			}

			// Owner.
			$info .= ( ( $perms & 0x0100 ) ? 'r' : '-' );
			$info .= ( ( $perms & 0x0080 ) ? 'w' : '-' );
			$info .= ( ( $perms & 0x0040 ) ?
						( ( $perms & 0x0800 ) ? 's' : 'x' ) :
						( ( $perms & 0x0800 ) ? 'S' : '-' ) );

			// Group.
			$info .= ( ( $perms & 0x0020 ) ? 'r' : '-' );
			$info .= ( ( $perms & 0x0010 ) ? 'w' : '-' );
			$info .= ( ( $perms & 0x0008 ) ?
						( ( $perms & 0x0400 ) ? 's' : 'x' ) :
						( ( $perms & 0x0400 ) ? 'S' : '-' ) );

			// World.
			$info .= ( ( $perms & 0x0004 ) ? 'r' : '-' );
			$info .= ( ( $perms & 0x0002 ) ? 'w' : '-' );
			$info .= ( ( $perms & 0x0001 ) ?
						( ( $perms & 0x0200 ) ? 't' : 'x' ) :
						( ( $perms & 0x0200 ) ? 'T' : '-' ) );

			return $info;
		}

		/**
		 * Copy of WP core `WP_Filesystem_Base::getnumchmodfromh()`: '-rw-r--r--' → '644'.
		 */
		public function getnumchmodfromh( $mode ) {
			$realmode = '';
			$legal    = array( '', 'w', 'r', 'x', '-' );
			$attarray = preg_split( '//', $mode );

			for ( $i = 0, $c = count( $attarray ); $i < $c; $i++ ) {
				$key = array_search( $attarray[ $i ], $legal, true );

				if ( $key ) {
					$realmode .= $legal[ $key ];
				}
			}

			$mode  = str_pad( $realmode, 10, '-', STR_PAD_LEFT );
			$trans = array(
				'-' => '0',
				'r' => '4',
				'w' => '2',
				'x' => '1',
			);
			$mode  = strtr( $mode, $trans );

			$newmode  = $mode[0];
			$newmode .= $mode[1] + $mode[2] + $mode[3];
			$newmode .= $mode[4] + $mode[5] + $mode[6];
			$newmode .= $mode[7] + $mode[8] + $mode[9];

			return $newmode;
		}

		abstract public function getchmod( $file );
		abstract public function get_contents( $file );
		abstract public function put_contents( $file, $contents, $mode = false );
		abstract public function chmod( $file, $mode = false, $recursive = false );
		abstract public function owner( $file );
		abstract public function group( $file );
		abstract public function copy( $source, $destination, $overwrite = false, $mode = false );
		abstract public function move( $source, $destination, $overwrite = false );
		abstract public function delete( $file, $recursive = false, $type = false );
		abstract public function exists( $path );
		abstract public function is_file( $file );
		abstract public function is_dir( $path );
		abstract public function is_readable( $file );
		abstract public function is_writable( $path );
		abstract public function mtime( $file );
		abstract public function size( $file );
		abstract public function mkdir( $path, $chmod = false, $chown = false, $chgrp = false );
		abstract public function rmdir( $path, $recursive = false );
		abstract public function dirlist( $path, $include_hidden = true, $recursive = false );
	}
}

if ( ! class_exists( 'WP_Filesystem_Direct' ) ) {
	class WP_Filesystem_Direct extends WP_Filesystem_Base {
		public function __construct( $arg = null ) {
			$this->method = 'direct';
			$this->errors = new WP_Error();
		}

		public function get_contents( $file ) {
			return @file_get_contents( $file );
		}

		public function put_contents( $file, $contents, $mode = false ) {
			$fp = @fopen( $file, 'wb' );

			if ( ! $fp ) {
				return false;
			}

			$data_length   = strlen( $contents );
			$bytes_written = fwrite( $fp, $contents );

			fclose( $fp );

			if ( $data_length !== $bytes_written ) {
				return false;
			}

			$this->chmod( $file, $mode );

			return true;
		}

		public function chown( $file, $owner, $recursive = false ) {
			if ( ! $this->exists( $file ) || ! function_exists( 'chown' ) ) {
				return false;
			}

			return @chown( $file, $owner );
		}

		public function chgrp( $file, $group, $recursive = false ) {
			if ( ! $this->exists( $file ) || ! function_exists( 'chgrp' ) ) {
				return false;
			}

			return @chgrp( $file, $group );
		}

		public function chmod( $file, $mode = false, $recursive = false ) {
			if ( ! $mode ) {
				if ( $this->is_file( $file ) ) {
					$mode = FS_CHMOD_FILE;
				} elseif ( $this->is_dir( $file ) ) {
					$mode = FS_CHMOD_DIR;
				} else {
					return false;
				}
			}

			if ( ! $recursive || ! $this->is_dir( $file ) ) {
				return chmod( $file, $mode );
			}

			// Is a directory, and we want recursive.
			$file     = trailingslashit( $file );
			$filelist = $this->dirlist( $file );

			foreach ( (array) $filelist as $filename => $filemeta ) {
				$this->chmod( $file . $filename, $mode, $recursive );
			}

			return true;
		}

		public function owner( $file ) {
			$owneruid = @fileowner( $file );

			if ( ! $owneruid ) {
				return false;
			}

			if ( ! function_exists( 'posix_getpwuid' ) ) {
				return $owneruid;
			}

			$ownerarray = posix_getpwuid( $owneruid );

			if ( ! $ownerarray ) {
				return false;
			}

			return $ownerarray['name'];
		}

		public function getchmod( $file ) {
			return substr( decoct( @fileperms( $file ) ), -3 );
		}

		public function group( $file ) {
			$gid = @filegroup( $file );

			if ( ! $gid ) {
				return false;
			}

			if ( ! function_exists( 'posix_getgrgid' ) ) {
				return $gid;
			}

			$grouparray = posix_getgrgid( $gid );

			if ( ! $grouparray ) {
				return false;
			}

			return $grouparray['name'];
		}

		public function copy( $source, $destination, $overwrite = false, $mode = false ) {
			if ( ! $overwrite && $this->exists( $destination ) ) {
				return false;
			}

			$rtval = copy( $source, $destination );

			if ( $mode ) {
				$this->chmod( $destination, $mode );
			}

			return $rtval;
		}

		public function move( $source, $destination, $overwrite = false ) {
			if ( ! $overwrite && $this->exists( $destination ) ) {
				return false;
			}

			if ( $overwrite && $this->exists( $destination ) && ! $this->delete( $destination, true ) ) {
				// Can't overwrite if the destination couldn't be deleted.
				return false;
			}

			// Try using rename first. if that fails (for example, source is read only) try copy.
			if ( @rename( $source, $destination ) ) {
				return true;
			}

			// Backward compatibility: Only fall back to `::copy()` for single files.
			if ( $this->is_file( $source ) && $this->copy( $source, $destination, $overwrite ) && $this->exists( $destination ) ) {
				$this->delete( $source );

				return true;
			} else {
				return false;
			}
		}

		public function delete( $file, $recursive = false, $type = false ) {
			if ( empty( $file ) ) {
				// Some filesystems report this as /, which can cause non-expected recursive deletion of all files in the filesystem.
				return false;
			}

			$file = str_replace( '\\', '/', $file ); // For Win32, occasional problems deleting files otherwise.

			if ( 'f' === $type || $this->is_file( $file ) ) {
				return @unlink( $file );
			}

			if ( ! $recursive && $this->is_dir( $file ) ) {
				return @rmdir( $file );
			}

			// At this point it's a folder, and we're in recursive mode.
			$file     = trailingslashit( $file );
			$filelist = $this->dirlist( $file, true );

			$retval = true;

			if ( is_array( $filelist ) ) {
				foreach ( $filelist as $filename => $fileinfo ) {
					if ( ! $this->delete( $file . $filename, $recursive, $fileinfo['type'] ) ) {
						$retval = false;
					}
				}
			}

			if ( file_exists( $file ) && ! @rmdir( $file ) ) {
				$retval = false;
			}

			return $retval;
		}

		public function exists( $path ) {
			return @file_exists( $path );
		}

		public function is_file( $file ) {
			return @is_file( $file );
		}

		public function is_dir( $path ) {
			return @is_dir( $path );
		}

		public function is_readable( $file ) {
			return @is_readable( $file );
		}

		public function is_writable( $path ) {
			return @is_writable( $path );
		}

		public function mtime( $file ) {
			return @filemtime( $file );
		}

		public function size( $file ) {
			return @filesize( $file );
		}

		public function mkdir( $path, $chmod = false, $chown = false, $chgrp = false ) {
			// Safe mode fails with a trailing slash under certain PHP versions.
			$path = untrailingslashit( $path );

			if ( empty( $path ) ) {
				return false;
			}

			if ( ! $chmod ) {
				$chmod = FS_CHMOD_DIR;
			}

			if ( ! @mkdir( $path ) ) {
				return false;
			}

			$this->chmod( $path, $chmod );

			if ( $chown ) {
				$this->chown( $path, $chown );
			}

			if ( $chgrp ) {
				$this->chgrp( $path, $chgrp );
			}

			return true;
		}

		public function rmdir( $path, $recursive = false ) {
			return $this->delete( $path, $recursive );
		}

		public function dirlist( $path, $include_hidden = true, $recursive = false ) {
			if ( $this->is_file( $path ) ) {
				$limit_file = basename( $path );
				$path       = dirname( $path );
			} else {
				$limit_file = false;
			}

			if ( ! $this->is_dir( $path ) || ! $this->is_readable( $path ) ) {
				return false;
			}

			$dir = dir( $path );

			if ( ! $dir ) {
				return false;
			}

			$path = trailingslashit( $path );
			$ret  = array();

			while ( false !== ( $entry = $dir->read() ) ) {
				$struc         = array();
				$struc['name'] = $entry;

				if ( '.' === $struc['name'] || '..' === $struc['name'] ) {
					continue;
				}

				if ( ! $include_hidden && '.' === $struc['name'][0] ) {
					continue;
				}

				if ( $limit_file && $struc['name'] !== $limit_file ) {
					continue;
				}

				$struc['perms']       = $this->gethchmod( $path . $entry );
				$struc['permsn']      = $this->getnumchmodfromh( $struc['perms'] );
				$struc['number']      = false;
				$struc['owner']       = $this->owner( $path . $entry );
				$struc['group']       = $this->group( $path . $entry );
				$struc['size']        = $this->size( $path . $entry );
				$struc['lastmodunix'] = $this->mtime( $path . $entry );
				$struc['lastmod']     = gmdate( 'M j', $struc['lastmodunix'] );
				$struc['time']        = gmdate( 'h:i:s', $struc['lastmodunix'] );
				$struc['type']        = $this->is_dir( $path . $entry ) ? 'd' : 'f';

				if ( 'd' === $struc['type'] ) {
					if ( $recursive ) {
						$struc['files'] = $this->dirlist( $path . $struc['name'], $include_hidden, $recursive );
					} else {
						$struc['files'] = array();
					}
				}

				$ret[ $struc['name'] ] = $struc;
			}

			$dir->close();
			unset( $dir );

			return $ret;
		}
	}
}
