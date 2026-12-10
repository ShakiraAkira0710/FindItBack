<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/icons.php';
require_once __DIR__ . '/../includes/submissions.php';
require_once __DIR__ . '/../includes/print_helpers.php';

requireCustodian();

$custodyOfficeName = getSystemSetting($pdo, 'custody_office_name', 'Supreme Student Government (SSG) Office');

$claimId = filter_input(INPUT_GET, 'claim_id', FILTER_VALIDATE_INT);
if (!$claimId) {
    http_response_code(400);
    die('Invalid claim reference.');
}

$stmt = $pdo->prepare("
    SELECT claims.*,
           items.id AS item_id, items.title AS item_title, items.category AS item_category,
           items.location AS item_location, items.item_date, items.type AS item_type,
           items.description AS item_description, items.identifying_features AS item_identifying_features,
           items.status AS item_status, items.storage_location AS item_storage_location,
           users.id AS claimant_id, users.name AS claimant_name, users.student_id AS claimant_student_id,
           users.user_type AS claimant_user_type,
           users.college_department AS claimant_college, users.academic_program AS claimant_program,
           users.year_level AS claimant_year_level,
           users.department_office AS claimant_dept_office, users.position AS claimant_position,
           verifier.name AS verifier_name,
           reviewer.name AS reviewer_name,
           releaser.name AS releaser_name
    FROM claims
    JOIN items ON claims.item_id = items.id
    JOIN users ON claims.user_id = users.id
    LEFT JOIN users AS verifier ON claims.verification_started_by = verifier.id
    LEFT JOIN users AS reviewer ON claims.reviewed_by = reviewer.id
    LEFT JOIN users AS releaser ON claims.released_by = releaser.id
    WHERE claims.id = ?
");
$stmt->execute([$claimId]);
$data = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$data) {
    http_response_code(404);
    die('Claim record not found.');
}

$docNo = 'CTU-DB-CVR-' . date('Y', strtotime($data['created_at'])) . '-' . str_pad((string)$data['id'], 5, '0', STR_PAD_LEFT);
logAudit($pdo, currentUserId(), 'view_claim_verification_record', 'claim', (int)$claimId, "Generated/viewed Claim Verification Record {$docNo}");

$infoRequests = fetchEntityInfoRequests($pdo, 'claim', [(int)$claimId])[(int)$claimId] ?? [];
$evidenceMeta = summarizeClaimEvidenceForPrint($data, $infoRequests);

$claimState = strtolower((string)$data['status']);
$statusMeta = [
    'pending'            => ['label' => 'Pending Initial Review', 'badge' => 'badge-gold'],
    'needs_information'  => ['label' => 'Needs Additional Information', 'badge' => 'badge-gold'],
    'under_verification' => ['label' => 'Under Verification', 'badge' => 'badge-navy'],
    'approved'           => ['label' => 'Approved (Awaiting Physical Collection)', 'badge' => 'badge-green'],
    'completed'          => ['label' => 'Approved & Physically Released', 'badge' => 'badge-green'],
    'rejected'           => ['label' => 'Rejected', 'badge' => 'badge-red'],
];
$decisionInfo = $statusMeta[$claimState] ?? ['label' => ucwords(str_replace('_', ' ', $claimState)), 'badge' => 'badge-navy'];

$reviewerDisplay = trim((string)($data['reviewer_name'] ?? '')) !== ''
    ? $data['reviewer_name']
    : (trim((string)($data['verifier_name'] ?? '')) !== '' ? $data['verifier_name'] : 'Not Yet Assigned');
$decisionDateDisplay = !empty($data['reviewed_at'])
    ? date('F d, Y · h:i A', strtotime($data['reviewed_at']))
    : 'Pending Decision';
$startedDateDisplay = !empty($data['verification_started_at'])
    ? date('F d, Y · h:i A', strtotime($data['verification_started_at']))
    : 'Not Recorded';
$printDate = date('F d, Y · h:i A');
$claimantType = ucfirst((string)($data['claimant_user_type'] ?? 'student'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Claim Verification Record - <?= htmlspecialchars($docNo, ENT_QUOTES, 'UTF-8') ?> - FindItBack</title>
    <?= renderPrintStyles('portrait') ?>
</head>
<body>

    <?= renderPrintActionsBar(BASE_URL . 'admin/claims.php?claim_id=' . (int)$claimId, 'Back to Claims Queue', 'Print Verification Record') ?>

    <div class="sheet">
        <?= renderPrintLetterhead('SSG OWNERSHIP CLAIM VERIFICATION RECORD', $custodyOfficeName) ?>

        <div class="doc-heading">
            <h2>Claim Verification &amp; Review Record</h2>
            <p>Internal SSG assessment log of claimant ownership evidence and decision outcome</p>
        </div>

        <div class="meta-bar">
            <div><strong>Record Ref:</strong> <?= htmlspecialchars($docNo, ENT_QUOTES, 'UTF-8') ?></div>
            <div><strong>Decision:</strong> <span class="badge <?= $decisionInfo['badge'] ?>"><?= htmlspecialchars($decisionInfo['label'], ENT_QUOTES, 'UTF-8') ?></span></div>
            <div><strong>Printed:</strong> <?= htmlspecialchars($printDate, ENT_QUOTES, 'UTF-8') ?></div>
        </div>

        <div class="section-title">1. Claim &amp; Subject Property</div>
        <table class="slip-table">
            <tr>
                <th>Claim Reference No.</th>
                <td><strong>Claim #<?= (int)$data['id'] ?></strong></td>
                <th>Claim Submitted Date</th>
                <td><?= htmlspecialchars(date('F d, Y · h:i A', strtotime($data['created_at'])), ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <tr>
                <th>Item Reference No.</th>
                <td><strong>Item #<?= (int)$data['item_id'] ?> — <?= htmlspecialchars($data['item_title'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                <th>Category / Location</th>
                <td><?= htmlspecialchars($data['item_category'] . ' · ' . $data['item_location'], ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <tr>
                <th>Item Description</th>
                <td colspan="3"><?= nl2br(htmlspecialchars($data['item_description'], ENT_QUOTES, 'UTF-8')) ?></td>
            </tr>
        </table>

        <div class="section-title">2. Claimant Identification (Operational Reference Only)</div>
        <table class="slip-table">
            <tr>
                <th>Claimant Name</th>
                <td><strong><?= htmlspecialchars($data['claimant_name'], ENT_QUOTES, 'UTF-8') ?></strong> (<?= htmlspecialchars($claimantType, ENT_QUOTES, 'UTF-8') ?>)</td>
                <th>Institutional ID No.</th>
                <td><strong><?= htmlspecialchars($data['claimant_student_id'] ?: 'Not Recorded', ENT_QUOTES, 'UTF-8') ?></strong></td>
            </tr>
            <tr>
                <th>Academic / Office Unit</th>
                <td colspan="3">
                    <?php if ($claimantType === 'Staff'): ?>
                        <?= htmlspecialchars(trim(($data['claimant_dept_office'] ?: 'Not Recorded') . (!empty($data['claimant_position']) ? ' · ' . $data['claimant_position'] : '')), ENT_QUOTES, 'UTF-8') ?>
                    <?php else: ?>
                        <?= htmlspecialchars(trim(($data['claimant_college'] ?: '') . (!empty($data['claimant_program']) ? ' · ' . $data['claimant_program'] : '') . (!empty($data['claimant_year_level']) ? ' (' . $data['claimant_year_level'] . ')' : '')) ?: 'Not Recorded', ENT_QUOTES, 'UTF-8') ?>
                    <?php endif; ?>
                </td>
            </tr>
        </table>

        <div class="section-title">3. Verification Method, Evidence Reviewed &amp; Questions</div>
        <table class="slip-table">
            <tr>
                <th>Verification Method</th>
                <td colspan="3"><?= htmlspecialchars($evidenceMeta['method'], ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
            <tr>
                <th>Claimant Statement</th>
                <td colspan="3"><?= nl2br(htmlspecialchars($data['message'], ENT_QUOTES, 'UTF-8')) ?></td>
            </tr>
            <tr>
                <th>Evidence Summary</th>
                <td colspan="3">
                    <?php if (!empty($evidenceMeta['summary_lines'])): ?>
                        <?php foreach ($evidenceMeta['summary_lines'] as $sLine): ?>
                            <div style="margin-bottom:4px;"><?= htmlspecialchars($sLine, ENT_QUOTES, 'UTF-8') ?></div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        Claim statement only; no additional attachment or structured evidence on record.
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <th>Verification Questions</th>
                <td colspan="3">
                    <?php
                    $hasQuestionContent = trim((string)($data['admin_verification_questions'] ?? '')) !== '' || !empty($infoRequests);
                    ?>
                    <?php if (!$hasQuestionContent): ?>
                        No verification questions issued.
                    <?php else: ?>
                        <?php if (!empty($data['admin_verification_questions'])): ?>
                            <div style="margin-bottom:6px;">
                                <strong>Recorded Verification Questions:</strong><br>
                                <?= nl2br(htmlspecialchars($data['admin_verification_questions'], ENT_QUOTES, 'UTF-8')) ?>
                            </div>
                        <?php endif; ?>
                        <?php foreach ($infoRequests as $req): ?>
                            <div style="border-top:1px dashed #cbd5e1; padding-top:5px; margin-top:5px;">
                                <strong><?= htmlspecialchars($req['reason_category'], ENT_QUOTES, 'UTF-8') ?></strong>
                                (<?= date('M d, Y h:i A', strtotime($req['created_at'])) ?> · <?= htmlspecialchars(ucfirst($req['status']), ENT_QUOTES, 'UTF-8') ?>):
                                <?= htmlspecialchars($req['message'], ENT_QUOTES, 'UTF-8') ?>
                                <?php if (!empty($req['verification_questions'])): ?>
                                    <br><em>Questions:</em> <?= htmlspecialchars($req['verification_questions'], ENT_QUOTES, 'UTF-8') ?>
                                <?php endif; ?>
                                <?php if (!empty($req['response_note'])): ?>
                                    <br><em>Claimant Response<?= !empty($req['responded_at']) ? ' (' . date('M d, Y h:i A', strtotime($req['responded_at'])) . ')' : '' ?>:</em>
                                    <?= htmlspecialchars($req['response_note'], ENT_QUOTES, 'UTF-8') ?>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </td>
            </tr>
        </table>

        <div class="section-title">4. Review Decision &amp; Audit Details</div>
        <table class="slip-table">
            <tr>
                <th>Current Decision</th>
                <td><strong><?= htmlspecialchars($decisionInfo['label'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                <th>Reviewing Personnel</th>
                <td><strong><?= htmlspecialchars($reviewerDisplay, ENT_QUOTES, 'UTF-8') ?></strong></td>
            </tr>
            <tr>
                <th>Verification Started</th>
                <td><?= htmlspecialchars($startedDateDisplay, ENT_QUOTES, 'UTF-8') ?></td>
                <th>Decision Date</th>
                <td><strong><?= htmlspecialchars($decisionDateDisplay, ENT_QUOTES, 'UTF-8') ?></strong></td>
            </tr>
            <tr>
                <th>Decision Remarks</th>
                <td colspan="3"><?= trim((string)($data['review_notes'] ?? '')) !== '' ? nl2br(htmlspecialchars($data['review_notes'], ENT_QUOTES, 'UTF-8')) : 'No remarks recorded.' ?></td>
            </tr>
            <?php if ($claimState === 'completed' && !empty($data['released_at'])): ?>
                <tr>
                    <th>Physical Release Logged</th>
                    <td colspan="3">
                        Released to <strong><?= htmlspecialchars($data['released_to'] ?: $data['claimant_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                        on <?= htmlspecialchars(date('F d, Y · h:i A', strtotime($data['released_at'])), ENT_QUOTES, 'UTF-8') ?>
                        by <?= htmlspecialchars($data['releaser_name'] ?: 'SSG Personnel', ENT_QUOTES, 'UTF-8') ?>.
                    </td>
                </tr>
            <?php endif; ?>
        </table>

        <div class="sig-footer">
            <div class="sig-box">
                <div class="sig-line">
                    <?= htmlspecialchars($reviewerDisplay !== 'Not Yet Assigned' ? $reviewerDisplay : '____________________________', ENT_QUOTES, 'UTF-8') ?>
                </div>
                <div class="sig-role">
                    Reviewing SSG Personnel / Evaluator<br>
                    <?= htmlspecialchars($custodyOfficeName, ENT_QUOTES, 'UTF-8') ?>
                </div>
            </div>
        </div>

        <?= renderPrintFooter($docNo, 'Confidential SSG Verification Record — Not for Public Distribution') ?>
    </div>

</body>
</html>
