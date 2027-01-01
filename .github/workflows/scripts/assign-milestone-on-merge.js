const { getAutoAssignMilestoneSelection } = require('./milestone-selection');

/**
 * Finds the PRs merged by a push to trunk. The merge queue can land several PRs in one push, one commit each.
 *
 * @param {Object} params - The parameters object
 * @param {Object} params.github - GitHub API client
 * @param {Object} params.context - GitHub Actions context
 * @return {Promise<Object[]>} Merged PRs, in merge order.
 */
const findMergedPullRequests = async ({ github, context }) => {
    const { before, after } = context.payload;
    const { data: comparison } = await github.rest.repos.compareCommitsWithBasehead({
        ...context.repo,
        basehead: `${before}...${after}`,
    });

    const merged = [];
    for (const { sha } of comparison.commits) {
        const { data: prs } = await github.rest.repos.listPullRequestsAssociatedWithCommit({
            ...context.repo,
            commit_sha: sha,
        });
        // A commit can also be listed under PRs that only contain it in their history.
        const pr = prs.find((candidate) => candidate.merged_at && candidate.merge_commit_sha === sha);
        if (pr) {
            merged.push(pr);
        }
    }
    return merged;
};

/**
 * Assigns a milestone to a merged PR based on the checkbox selection.
 *
 * @param {Object} params - The parameters object
 * @param {Object} params.github - GitHub API client
 * @param {Object} params.context - GitHub Actions context
 * @param {Object} params.core - GitHub Actions core utilities
 * @param {Object} params.pr - The merged PR
 */
const assignMilestone = async ({ github, context, core, pr }) => {
    const prNumber = pr.number;
    const { owner, repo } = context.repo;
    // Not the PR's own base ref: for stacked PRs that is the parent PR's branch, which is deleted on merge.
    const baseRef = 'trunk';

    core.info(`Repository: ${owner}/${repo}, PR: #${prNumber}, Base ref: ${baseRef}`);

    if (pr.milestone) {
        core.info(`Milestone "${pr.milestone.title}" is already set. Skipping automatic assignment.`);
        return;
    }

    const nextVersionSelection = getAutoAssignMilestoneSelection(pr.body);

    if (!nextVersionSelection.checked) {
        const warningMessage = 'This pull request was merged without a milestone, and the checkbox to assign one automatically was not selected. Please assign a milestone manually.';

        await github.rest.issues.createComment({
            owner: owner,
            repo: repo,
            issue_number: prNumber,
            body: `⚠️ ${warningMessage}`
        });

        core.warning(`PR #${prNumber}: ${warningMessage}`);
        return;
    }

    core.info(`Fetching woocommerce.php from ${owner}/${repo}@${baseRef}`);
    const { data: fileData } = await github.rest.repos.getContent({
        owner: owner,
        repo: repo,
        path: 'plugins/woocommerce/woocommerce.php',
        ref: baseRef
    });

    const wcFileContent = Buffer.from(fileData.content, 'base64').toString('utf8');
    const versionMatch = wcFileContent.match(/^\s*\*\s*Version:\s*(.+)$/m);
    if (!versionMatch) {
        core.warning(`Could not parse WooCommerce version from woocommerce.php plugin header`);
        return;
    }

    let version = versionMatch[1].trim().replace(/-dev$/, '');
    const [major, minor] = version.split('.').map(Number);

    core.info(`Parsed version: ${versionMatch[1].trim()} -> ${major}.${minor}`);

    // If the release branch for this version already exists, the version in trunk
    // hasn't been bumped yet — target the next milestone instead.
    version = `${major}.${minor}`;
    try {
        await github.rest.repos.getBranch({ owner: owner, repo: repo, branch: `release/${version}` });
        core.info(`Branch release/${version} exists, advancing to next version`);
        version = (Number(version) + 0.1).toFixed(1);
    } catch (error) {
        if (error.status !== 404) throw error;
    }

    const targetMilestone = `${version}.0`;

    core.info(`PR #${prNumber} targets next main release`);
    core.info(`Looking for milestone: ${targetMilestone}`);

    const { data: milestones } = await github.rest.issues.listMilestones({
        owner: owner,
        repo: repo,
        state: 'open'
    });

    const milestone = milestones.find(m => m.title === targetMilestone);
    if (!milestone) {
        const warningMessage = `Could not find milestone "${targetMilestone}". Please assign a milestone manually.\n\nAvailable open milestones: ${milestones.map(m => m.title).join(', ')}`;

        await github.rest.issues.createComment({
            owner: owner,
            repo: repo,
            issue_number: prNumber,
            body: `⚠️ ${warningMessage}`
        });

        core.warning(warningMessage);
        return;
    }

    await github.rest.issues.update({
        owner: owner,
        repo: repo,
        issue_number: prNumber,
        milestone: milestone.number
    });

    core.info(`Successfully assigned milestone "${targetMilestone}" to PR #${prNumber}`);
};

/**
 * Assigns milestones to every PR merged by a push to trunk.
 *
 * @param {Object} params - The parameters object
 * @param {Object} params.github - GitHub API client
 * @param {Object} params.context - GitHub Actions context
 * @param {Object} params.core - GitHub Actions core utilities
 */
module.exports = async ({ github, context, core }) => {
    const prs = await findMergedPullRequests({ github, context });
    if (!prs.length) {
        core.info('No pull request was merged by this push.');
        return;
    }

    const failures = [];
    for (const pr of prs) {
        try {
            await assignMilestone({ github, context, core, pr });
        } catch (error) {
            failures.push(`PR #${pr.number}: ${error.message}`);
        }
    }

    if (failures.length) {
        core.setFailed(failures.join('\n'));
    }
};
