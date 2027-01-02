const assert = require('node:assert/strict');
const test = require('node:test');

const assignMilestoneOnMerge = require('./assign-milestone-on-merge');

const CHECKED = '- [x] Automatically assign milestone for the **[next WooCommerce version](link)**';
const UNCHECKED = CHECKED.replace('[x]', '[ ]');

const FAILING_PR = 500;

const notFound = () => Object.assign(new Error('Not Found'), { status: 404 });

const mergedPr = (number, overrides = {}) => ({
    number,
    body: CHECKED,
    base: { ref: 'trunk' },
    milestone: null,
    merged_at: '2026-12-29T20:41:14Z',
    merge_commit_sha: `sha-${number}`,
    ...overrides,
});

/**
 * Runs the script for a push whose commits map to the given lists of associated PRs.
 */
const run = async (prsByCommit) => {
    const updates = [];
    const failures = [];
    const comments = [];
    const github = {
        rest: {
            repos: {
                compareCommitsWithBasehead: async ({ basehead }) => {
                    assert.equal(basehead, 'old...new');
                    return { data: { commits: Object.keys(prsByCommit).map((sha) => ({ sha })) } };
                },
                listPullRequestsAssociatedWithCommit: async ({ commit_sha }) => {
                    if (!prsByCommit[commit_sha]) {
                        throw new Error('Bad Gateway');
                    }
                    return { data: prsByCommit[commit_sha] };
                },
                getContent: async ({ ref }) => {
                    if (ref !== 'trunk') {
                        throw notFound();
                    }
                    const content = Buffer.from(' * Version: 11.6.0-dev\n').toString('base64');
                    return { data: { content } };
                },
                getBranch: async () => {
                    throw notFound();
                },
            },
            issues: {
                listMilestones: async () => ({ data: [{ title: '11.6.0', number: 42 }] }),
                update: async ({ issue_number, milestone }) => {
                    if (issue_number === FAILING_PR) {
                        throw new Error('Server Error');
                    }
                    updates.push([issue_number, milestone]);
                },
                createComment: async ({ issue_number }) => comments.push(issue_number),
            },
        },
    };
    const context = {
        repo: { owner: 'woocommerce', repo: 'woocommerce' },
        payload: { before: 'old', after: 'new' },
    };
    const core = { info: () => {}, warning: () => {}, setFailed: (message) => failures.push(message) };

    await assignMilestoneOnMerge({ github, context, core });
    return { updates, failures, comments };
};

test('assigns the milestone to every PR in the push, including stacked PRs', async () => {
    const { updates, failures } = await run({
        'sha-1': [mergedPr(1)],
        'sha-2': [mergedPr(2, { base: { ref: 'add/bottom-of-the-stack' } })],
    });

    assert.deepEqual(failures, []);
    assert.deepEqual(updates, [[1, 42], [2, 42]]);
});

test('comments on a PR without a selection and still assigns the others', async () => {
    const { updates, failures, comments } = await run({
        'sha-1': [mergedPr(1, { body: UNCHECKED })],
        'sha-2': [mergedPr(2, { body: null })],
        'sha-3': [mergedPr(3)],
    });

    assert.deepEqual(comments, [1, 2]);
    assert.deepEqual(updates, [[3, 42]]);
    assert.deepEqual(failures, []);
});

test('fails the run when a lookup or an update fails and still assigns the others', async () => {
    const { updates, failures } = await run({
        'failed-lookup': null,
        'sha-500': [mergedPr(FAILING_PR)],
        'sha-2': [mergedPr(2)],
    });

    assert.deepEqual(updates, [[2, 42]]);
    assert.equal(failures.length, 1);
    assert.match(failures[0], /failed-lookup/);
    assert.match(failures[0], /sha-500/);
});

test('keeps an existing milestone', async () => {
    const { updates, failures } = await run({
        'sha-1': [mergedPr(1, { milestone: { title: '11.5.0' } })],
    });

    assert.deepEqual(failures, []);
    assert.deepEqual(updates, []);
});

test('ignores PRs that the pushed commit did not merge', async () => {
    const { updates, failures } = await run({
        'direct-push': [mergedPr(1), mergedPr(2, { merged_at: null, merge_commit_sha: 'direct-push' })],
    });

    assert.deepEqual(failures, []);
    assert.deepEqual(updates, []);
});
