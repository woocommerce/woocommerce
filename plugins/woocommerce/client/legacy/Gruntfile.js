module.exports = function ( grunt ) {
	'use strict';
	var sass = require( 'sass' );

	/**
	 * Rename DOMPurify's Trusted Types policy so it does not collide with other
	 * DOMPurify copies on the same page. Fails the build if the upstream line changes.
	 *
	 * @param {string} content The contents of DOMPurify's dist/purify.js.
	 * @return {string} The contents with the policy renamed.
	 */
	function renameDompurifyPolicy( content ) {
		var policyName = /(\bpolicyName\s*=\s*)(['"])dompurify\2/g;
		var matches = content.match( policyName ) || [];

		if ( matches.length !== 1 ) {
			grunt.fail.fatal(
				'Expected one Trusted Types policy name in dompurify/dist/purify.js, found ' +
					matches.length +
					'. Update renameDompurifyPolicy() in Gruntfile.js.'
			);
		}

		return content.replace( policyName, '$1$2woocommerce-dompurify$2' );
	}

	grunt.initConfig( {
		// Setting folder templates.
		dirs: {
			css: 'css',
			// Write directly to the plugin's `assets/css` so PHP enqueues
			// from the final location with no intermediate rsync step.
			cssDest: '../../assets/css',
			fonts: 'assets/fonts',
			images: 'assets/images',
			js: 'js',
			// See `cssDest`. The plugin enqueues from `assets/js`.
			jsDest: '../../assets/js',
		},


		// Sass linting with Stylelint.
		stylelint: {
			options: {
				configFile: '.stylelintrc',
			},
			// select2.scss is excluded through `ignoreFiles` in .stylelintrc,
			// so a direct stylelint run skips it too.
			all: [ '<%= dirs.css %>/*.scss' ],
		},

		// Minify .js files.
		uglify: {
			options: {
				parse: {
					strict: false,
				},
				output: {
					comments: /@license|@preserve|^!/,
				},
			},
			js_assets: {
				files: [
					{
						expand: true,
						cwd: '<%= dirs.jsDest %>/',
						src: [ '**/*.js', '!**/*.min.js' ],
						extDot: 'last',
						dest: '<%= dirs.jsDest %>',
						ext: '.min.js',
					},
				],
			},
		},

		// Compile all .scss files.
		sass: {
			compile: {
				options: {
					implementation: sass,
					sourceMap: false,
				},
				files: [
					{
						expand: true,
						cwd: '<%= dirs.css %>/',
						src: [ '*.scss' ],
						dest: '<%= dirs.css %>/',
						ext: '.css',
					},
				],
			},
		},

		// Generate RTL .css files.
		rtlcss: {
			woocommerce: {
				expand: true,
				cwd: '<%= dirs.css %>',
				src: [ '*.css', '!select2.css', '!*-rtl.css' ],
				dest: '<%= dirs.css %>/',
				ext: '-rtl.css',
			},
		},

		// Minify all .css files.
		cssmin: {
			minify: {
				files: [
					{
						expand: true,
						cwd: '<%= dirs.css %>/',
						src: [ '*.css' ],
						dest: '<%= dirs.css %>/',
						ext: '.css',
					},
					{
						expand: true,
						cwd: '<%= dirs.css %>/photoswipe/',
						src: [ '*.css', '!*.min.css' ],
						dest: '<%= dirs.css %>/photoswipe/',
						ext: '.min.css',
					},
					{
						expand: true,
						cwd: '<%= dirs.css %>/photoswipe/default-skin/',
						src: [ '*.css', '!*.min.css' ],
						dest: '<%= dirs.css %>/photoswipe/default-skin/',
						ext: '.min.css',
					},
				],
			},
		},

		concat: {
			// Concatenate select2.css onto the admin.css files.
			css: {
				files: {
					'<%= dirs.css %>/admin.css': [
						'<%= dirs.css %>/select2.css',
						'<%= dirs.css %>/admin.css',
					],
					'<%= dirs.css %>/admin-rtl.css': [
						'<%= dirs.css %>/select2.css',
						'<%= dirs.css %>/admin-rtl.css',
					],
				},
			},
			// Concatenate number validation and maybe modify decimal utility functions with shipping zone methods
			js: {
				files: {
					'<%= dirs.jsDest %>/admin/wc-shipping-zone-methods.js': [
						'<%= dirs.js %>/admin/utils/number-validation.js',
						'<%= dirs.js %>/admin/utils/maybe-modify-decimal.js',
						'<%= dirs.jsDest %>/admin/wc-shipping-zone-methods.js',
					],
				},
			},
		},

		// The css tasks process files in place, so move them
		// to their final location afterwards.
		move: {
			css: {
				files: [
					{
						src: '<%= dirs.css %>/*.css',
						dest: '<%= dirs.cssDest %>/',
					},
					{
						src: '<%= dirs.css %>/photoswipe/*.min.css',
						dest: '<%= dirs.cssDest %>/photoswipe/',
					},
					{
						src:
							'<%= dirs.css %>/photoswipe/default-skin/*.min.css',
						dest: '<%= dirs.cssDest %>/photoswipe/default-skin/',
					},
				],
			},
		},
		copy: {
			css: {
				files: [
					{
						cwd: '<%= dirs.css %>',
						expand: true,
						src: 'photoswipe/**',
						dest: '<%= dirs.cssDest %>/',
					},
					{
						cwd: '<%= dirs.css %>',
						expand: true,
						src: 'jquery-ui/**',
						dest: '<%= dirs.cssDest %>/',
					},
					{
						cwd: '<%= dirs.css %>',
						expand: true,
						src: '*.scss',
						dest: '<%= dirs.cssDest %>/',
					},
				],
			},
			js: {
				files: [
					{
						cwd: '<%= dirs.js %>/',
						expand: true,
						src: [ '**', '!admin/utils/**', '!**/test/**' ],
						dest: '<%= dirs.jsDest %>/',
					},
					{
						expand: true,
						flatten: true,
						src: ['node_modules/sourcebuster/dist/sourcebuster*','node_modules/sourcebuster/LICENSE'],
						dest: '<%= dirs.jsDest %>/sourcebuster/',
					},
				],
			},
			// Served as the `wc-dompurify` script. Built from the npm package so it stays on
			// the version .syncpackrc pins for @woocommerce/sanitize.
			dompurify: {
				options: {
					process: renameDompurifyPolicy,
				},
				files: [
					{
						src: 'node_modules/dompurify/dist/purify.js',
						dest: '<%= dirs.jsDest %>/dompurify/purify.js',
					},
				],
			},
		},
	} );

	// Load NPM tasks to be used here.
	grunt.loadNpmTasks( 'grunt-sass' );
	grunt.loadNpmTasks( 'grunt-rtlcss' );
	grunt.loadNpmTasks( 'grunt-stylelint' );
	grunt.loadNpmTasks( 'grunt-contrib-uglify-es' );
	grunt.loadNpmTasks( 'grunt-contrib-cssmin' );
	grunt.loadNpmTasks( 'grunt-contrib-concat' );
	grunt.loadNpmTasks( 'grunt-contrib-copy' );
	grunt.loadNpmTasks( 'grunt-newer' );
	grunt.loadNpmTasks( 'grunt-move' );

	// Register tasks.
	grunt.registerTask( 'default', [ 'js', 'css' ] );

	grunt.registerTask( 'js', [
		'copy:js',
		'copy:dompurify',
		'concat:js',
		'uglify:js_assets',
	] );

	grunt.registerTask( 'css', [
		'sass',
		'rtlcss',
		'cssmin',
		'concat:css',
		'move:css',
		'copy:css',
	] );

	grunt.registerTask( 'assets', [ 'js', 'css' ] );

	grunt.registerTask( 'e2e-build', [ 'uglify:js_assets', 'css' ] );

	// Only an alias to 'default' task.
	grunt.registerTask( 'dev', [ 'default' ] );

	grunt.registerTask(
		'watch',
		'Rebuild js/css assets when their sources change.',
		function () {
			const chokidar = require( 'chokidar' );
			this.async(); // Keep this task alive until SIGINT.

			let running = false;
			const pending = new Set();
			const runQueued = ( tasks ) => {
				tasks.forEach( ( task ) => pending.add( task ) );
				if ( running ) {
					return;
				}
				running = true;
				const next = [ ...pending ];
				pending.clear();
				grunt.util.spawn(
					{
						grunt: true,
						args: next,
						opts: { stdio: 'inherit' },
					},
					() => {
						running = false;
						if ( pending.size > 0 ) {
							// Drain the queue.
							runQueued( [] );
						}
					}
				);
			};

			chokidar
				.watch( [ 'css/*.scss' ], { ignoreInitial: true } )
				.on( 'all', () =>
					runQueued( [
						'sass',
						'rtlcss',
						'cssmin',
						'concat:css',
						'move:css',
						'copy:css',
					] )
				);

			chokidar
				.watch( [ 'js/**/*.js', 'Gruntfile.js' ], {
					ignoreInitial: true,
					ignored: '**/*.min.js',
				} )
				.on( 'all', () =>
					runQueued( [
						'copy:js',
						'concat:js',
						'newer:uglify',
					] )
				);

			runQueued( [ 'assets' ] );
			grunt.log.writeln( 'Watching css/ and js/ for changes...' );
		}
	);
};
