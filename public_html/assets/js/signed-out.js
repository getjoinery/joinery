/**
 * What this browser forgets when a person signs out: every localStorage entry
 * whose name starts with 'jy_key:'. A script that keeps a person's key or
 * password in the browser (an AI key the site never sees, say) names its entry
 * so, and the next person at the browser finds none. Loaded by every sign-out
 * page (views/logout.php and a theme's copy of it).
 *
 * @version 1.0
 */
(function () {
	'use strict';
	try {
		for (var i = window.localStorage.length - 1; i >= 0; i--) {
			var name = window.localStorage.key(i);
			if (name && name.indexOf('jy_key:') === 0) window.localStorage.removeItem(name);
		}
	} catch (e) { /* a browser that keeps nothing has nothing to forget */ }
})();
