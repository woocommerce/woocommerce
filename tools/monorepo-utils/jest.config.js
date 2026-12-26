/** @type {import('ts-jest').JestConfigWithTsJest} */
module.exports = {
	watchman: false,
	preset: 'ts-jest',
	testEnvironment: 'node',
	rootDir: './',
	roots: [ '<rootDir>/src' ],
};
