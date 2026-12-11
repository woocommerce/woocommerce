/**
 * Open a URL in the current window. In its own module so that tests can replace it: the test
 * environment can't navigate.
 */
export const goTo = ( url: string ) => {
	window.location.href = url;
};
