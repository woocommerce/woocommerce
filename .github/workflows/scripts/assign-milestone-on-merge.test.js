const assert = require('node:assert/strict');
const test = require('node:test');

const assignMilestoneOnMerge = require('./assign-milestone-on-merge');

const notFound = () => Object.assign(new Error('Not Found'), { status: 404 });

test('assigns the milestone when the base branch of a stacked PR is already deleted', async () => {
    const updates = [];
    const failures = [];

    const github = {
        rest: {
            repos: {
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
                update: async (params) => updates.push(params),
            },
        },
    };
    const context = {
        payload: {
            pull_request: {
                number: 2,
                body: '- [x] Automatically assign milestone for the **[next WooCommerce version](link)**',
                base: { ref: 'add/bottom-of-the-stack' },
                milestone: null,
            },
            repository: { name: 'woocommerce', owner: { login: 'woocommerce' } },
        },
    };
    const core = { info: () => {}, warning: () => {}, setFailed: (message) => failures.push(message) };

    await assignMilestoneOnMerge({ github, context, core });

    assert.deepEqual(failures, []);
    assert.deepEqual(updates, [
        { owner: 'woocommerce', repo: 'woocommerce', issue_number: 2, milestone: 42 },
    ]);
});
