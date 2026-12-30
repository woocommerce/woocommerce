const { getAutoAssignMilestoneSelection } = require('./milestone-selection');

/**
 * Assigns a milestone to a merged PR based on the checkbox selection.
 *
 * @param {Object} params - The parameters object
 * @param {Object} params.github - GitHub API client
 * @param {Object} params.context - GitHub Actions context
 * @param {Object} params.core - GitHub Actions core utilities
 */
module.exports = async ({ github, context, core }) => {
    const prNumber = context.payload.pull_request.number;
    const body = context.payload.pull_request.body || '';
    const owner = context.payload.repository.owner.login;
    const repo = context.payload.repository.name;
    // Not the PR's own base ref: for stacked PRs that is the parent PR's branch, which is deleted on merge.
    const baseRef = 'trunk';

    core.info(`Repository: ${owner}/${repo}, Base ref: ${baseRef}`);

    const existingMilestone = context.payload.pull_request.milestone;
    if (existingMilestone) {
        core.info(`Milestone "${existingMilestone.title}" is already set. Skipping automatic assignment.`);
        return;
    }

    const nextVersionSelection = getAutoAssignMilestoneSelection(body);

    if (!nextVersionSelection.found) {
        core.setFailed('Milestone selection checkbox not found in PR description. Cannot assign milestone.');
        return;
    }

    if (!nextVersionSelection.checked) {
        core.setFailed('Auto-assign checkbox not selected. Cannot assign milestone.');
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
