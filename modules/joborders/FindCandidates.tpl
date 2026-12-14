<?php TemplateUtility::printHeader('Find Candidates', array()); ?>
<?php TemplateUtility::printHeaderBlock(); ?>
<?php TemplateUtility::printTabs($this->active); ?>
<?php
$index = CATSUtility::getIndexName();
$jobID = (int) $this->job['jobOrderID'];
$criteria = $this->criteria;
$matches = $this->matches;
$feedback = $this->pipelineFeedback;
$feedbackCandidateID = $feedback ? (int) $feedback['candidateID'] : 0;
$feedbackInResults = $feedbackCandidateID && in_array($feedbackCandidateID, array_column($matches['rows'], 'candidate_id'));

$formCriteria = array_diff_key($criteria, array('postcodeSource' => true, 'requirementReview' => true));
$query = array('m' => 'joborders', 'a' => 'findCandidates', 'jobOrderID' => $jobID) + $formCriteria;
$postcodeSources = array('job' => 'Job Order worksite', 'description' => 'Worksite in job description',
    'company' => 'Company postcode (provisional)', 'entered' => 'Entered worksite postcode');
$inputs = array('title' => 'Job title',
    'required' => 'Required skills or qualifications', 'desirable' => 'Desirable skills or qualifications',
    'keywords' => 'Keywords or phrases', 'sector' => 'Industry');
$geography = defined('POSTCODE_SEARCH_ENABLED') && POSTCODE_SEARCH_ENABLED;
if ($geography)
{
    $inputs += array('postcode' => 'Origin postcode', 'country' => 'Country code', 'radius' => 'Radius');
}
$selects = array(
    'status' => array('Candidate status', array('active' => 'Active', 'inactive' => 'Inactive', 'any' => 'Any')),
    'availability' => array('Availability date', array('any' => 'Any', 'now' => 'Today or earlier', 'future' => 'Future date', 'unknown' => 'Date unknown')),
    'freshness' => array('Last meaningful contact', CandidateContactHistory::freshnessOptions()),
    'sort' => array('Sort by', array('relevance' => 'Relevance', 'distance' => 'Nearest first', 'contact' => 'Most recent meaningful contact')),
    'mode' => array('Matching', array('broad' => 'Broad', 'strict' => 'Strict')),
    'minimum' => array('Minimum match points', array('0' => 'Any', '20' => '20+', '40' => '40+', '60' => '60+', '80' => '80+'))
);
if ($geography)
{
    $selects['unit'] = array('Distance unit', array('mi' => 'Miles', 'km' => 'Kilometres'));
}
else
{
    unset($selects['sort'][1]['distance']);
}
?>
<style type="text/css">
.candidate-discovery-form { margin: 12px 0 18px; padding: 12px; background: #f4f6f9; border: 1px solid #dbe2ed; }
.candidate-discovery-fields { display: flex; flex-wrap: wrap; gap: 10px 14px; margin: 0 0 10px; }
.candidate-discovery-fields label { flex: 1 1 165px; }
.candidate-discovery-fields label.match-wide { flex-basis: 230px; }
.candidate-discovery-fields input, .candidate-discovery-fields select { display: block; box-sizing: border-box; width: 100%; margin-top: 4px; }
.candidate-discovery-table { width: 100%; }
.candidate-discovery-table th, .candidate-discovery-table td { text-align: left; padding: 7px; vertical-align: top; }
.candidate-discovery-table ul { margin: 0; padding-left: 15px; }
.candidate-discovery-table form { margin: 0; }
.candidate-discovery-table small { color: #4a5565; }
.candidate-discovery-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; }
.candidate-discovery-pipeline-button, .candidate-discovery-pipeline-confirmed { white-space: nowrap; }
.candidate-discovery-pipeline-button:enabled { cursor: pointer; }
.candidate-discovery-pipeline-button:enabled:hover { color: #153d64; background: #e6f0fa; border-color: #4b7ba7; }
.candidate-discovery-pipeline-button:enabled:active { background: #c7ddf3; box-shadow: inset 0 2px 3px rgba(0, 0, 0, .2); }
.candidate-discovery-pipeline-button:focus, .candidate-discovery-pipeline-feedback:focus {
    outline: 2px solid #245a91; outline-offset: 2px;
}
.candidate-discovery-pipeline-button:disabled { color: #3e4b58; background: #e9edf1; cursor: wait; }
.candidate-discovery-pipeline-confirmed { color: #176536; font-weight: bold; }
.candidate-discovery-pipeline-progress { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0, 0, 0, 0); }
.candidate-discovery-table .candidate-discovery-pipeline-feedback { margin: 5px 0 0; white-space: normal; }
.candidate-discovery-pipeline-feedback[role="alert"] { color: #962626; }
</style>
<main id="main" class="container-fluid py-2">
<div id="contents">
    <h2>Find Candidates</h2>
    <p>Job Order <a href="<?php $this->_($index . '?m=joborders&a=show&jobOrderID=' . $jobID); ?>"><?php $this->_($this->job['title']); ?></a></p>
    <form method="get" action="<?php $this->_($index); ?>" class="candidate-discovery-form">
        <input type="hidden" name="m" value="joborders" />
        <input type="hidden" name="a" value="findCandidates" />
        <input type="hidden" name="jobOrderID" value="<?php echo $jobID; ?>" />
        <div class="candidate-discovery-fields">
            <?php foreach ($inputs as $key => $label): ?>
                <label<?php if (in_array($key, array('required', 'desirable', 'keywords'), true)): ?> class="match-wide"<?php endif; ?>>
                    <?php $this->_($label); ?>
                    <input class="form-control form-control-sm" type="text" name="<?php $this->_($key); ?>" value="<?php $this->_(isset($criteria[$key]) ? $criteria[$key] : ''); ?>"<?php if ($key === 'radius'): ?> inputmode="decimal"<?php endif; ?> />
                    <?php if ($key === 'postcode' && isset($criteria['postcodeSource'], $postcodeSources[$criteria['postcodeSource']])): ?>
                        <small><?php $this->_($postcodeSources[$criteria['postcodeSource']]); ?></small>
                    <?php endif; ?>
                </label>
            <?php endforeach; ?>
            <?php foreach ($selects as $key => $select): ?>
                <label>
                    <?php $this->_($select[0]); ?>
                    <select class="form-select form-select-sm" name="<?php $this->_($key); ?>">
                        <?php foreach ($select[1] as $value => $label): ?>
                            <option value="<?php $this->_($value); ?>"<?php if (isset($criteria[$key]) && $criteria[$key] === (string) $value): ?> selected="selected"<?php endif; ?>><?php $this->_($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endforeach; ?>
        </div>
        <?php if (!empty($criteria['requirementReview'])): ?>
            <p>Review these excerpts from the Job Order description. Add any mandatory skills or qualifications to the Required field.</p>
            <ul>
                <?php foreach ($criteria['requirementReview'] as $excerpt => $reason): ?>
                    <li><q><?php $this->_($excerpt); ?></q> <small><?php $this->_($reason); ?></small></li>
                <?php endforeach; ?>
            </ul>
            <label><input type="checkbox" name="reviewed" value="1"<?php if (!empty($criteria['reviewed'])): ?> checked="checked"<?php endif; ?> /> I reviewed the required criteria</label>
        <?php endif; ?>
        <div class="candidate-discovery-actions">
            <button type="submit" class="button">Find Candidates</button>
            <a href="<?php $this->_($index . '?m=joborders&a=findCandidates&jobOrderID=' . $jobID); ?>">Reset to Job Order</a>
            <small>Separate terms with commas. Leave the radius blank to search at any distance.</small>
        </div>
    </form>
    <?php if ($feedback && !$feedbackInResults): ?>
        <p id="discovery-candidate-<?php echo $feedbackCandidateID; ?>" class="note candidate-discovery-pipeline-feedback"
            role="<?php echo $feedback['error'] ? 'alert' : 'status'; ?>" tabindex="-1"><?php $this->_($feedback['text']); ?></p>
    <?php endif; ?>
    <?php if ($this->error !== ''): ?>
        <p class="note" role="alert"><?php $this->_($this->error); ?></p>
    <?php else: ?>
        <?php if ($matches['notice'] !== ''): ?><p role="status"><?php $this->_($matches['notice']); ?></p><?php endif; ?>
        <p class="note"><?php echo number_format($matches['total']); ?> matching candidates</p>
        <?php if (!empty($matches['directCount'])): ?>
            <p><?php echo number_format($matches['directCount']); ?> with matching CV roles<?php if (!empty($criteria['required'])): ?> and all entered requirements evidenced<?php endif; ?></p>
        <?php endif; ?>
        <?php if (!$matches['rows']): ?>
            <p>Try a broader title, fewer requirements, a wider radius, or a different contact filter.</p>
        <?php else: ?>
            <table class="table table-sm candidate-discovery-table">
                <thead><tr>
                    <th scope="col">Candidate</th><th scope="col">Role and location</th><th scope="col">Status and availability</th>
                    <th scope="col">Last Contact</th>
                    <th scope="col">Matching evidence</th><th scope="col">Match points</th><th scope="col">Pipeline</th>
                </tr></thead>
                <tbody>
                <?php foreach ($matches['rows'] as $number => $row): ?>
                    <?php $contact = $row['contact_history']; $candidateID = (int) $row['candidate_id']; ?>
                    <tr id="discovery-candidate-<?php echo $candidateID; ?>" class="<?php TemplateUtility::printAlternatingRowClass($number); ?>">
                        <td>
                            <a href="<?php $this->_($index . '?m=candidates&a=show&candidateID=' . (int) $row['candidate_id']); ?>"><?php $this->_(trim($row['first_name'] . ' ' . $row['last_name'])); ?></a>
                            <?php $attachment = null; ?>
                            <?php if (!empty($row['resume_id']) &&
                                $this->getUserAccessLevel('attachments.getAttachment') >= ACCESS_LEVEL_READ &&
                                CandidateAuthorization::canAccessCandidateAttachment($row['resume_id'], $attachment) &&
                                (int) $attachment['dataItemType'] === DATA_ITEM_CANDIDATE &&
                                (int) $attachment['dataItemID'] === $candidateID &&
                                $attachment['contentType'] !== 'catsbackup'): ?>
                                <br /><a target="_blank" rel="noopener" href="<?php $this->_(html_entity_decode($attachment['retrievalURL'], ENT_QUOTES, 'UTF-8')); ?>">View CV</a>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($row['recent_title']): ?>
                                <?php $this->_($row['recent_title']); ?><br /><small>Recent CV role</small><br />
                            <?php elseif ($row['sought_title']): ?>
                                <?php $this->_(CandidateMatchCriteria::clean($row['sought_title'], 120)); ?><br /><small>Position sought</small><br />
                            <?php endif; ?>
                            <?php $this->_(implode(', ', array_filter(array($row['city'], $row['state'])))); ?>
                            <?php if ($row['distance_miles'] !== null): ?>
                                <br /><?php echo number_format((float) $row['distance_miles'] * ($criteria['unit'] === 'km' ? PostcodeCoordinates::KM_PER_MILE : 1), 1); ?> <?php $this->_($criteria['unit']); ?>
                            <?php elseif ($geography && !empty($matches['originResolved'])): ?>
                                <br /><small>Distance unknown</small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <strong>Status</strong> · <?php echo (int) $row['is_active'] === 1 ? 'Active' : 'Inactive'; ?><br />
                            <?php if ($row['date_available']): ?>
                                <small>Availability date · <?php $this->_(date('j M Y', strtotime($row['date_available']))); ?></small>
                            <?php else: ?><small>Availability date unknown</small><?php endif; ?>
                            <?php if ($row['availability_text']): ?>
                                <br /><small>Availability note · <?php $this->_(CandidateMatchCriteria::clean($row['availability_text'], 80)); ?></small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($contact['last_contact'])): ?>
                                <strong><?php $this->_(date('j M Y', strtotime($contact['last_contact']))); ?></strong>
                                <br /><small>Call (talked) · <?php $this->_($contact['contact_days'] === 0 ? 'Today'
                                    : ($contact['contact_days'] === 1 ? '1 day ago' : $contact['contact_days'] . ' days ago')); ?></small>
                            <?php elseif (!empty($contact['last_unclassified'])): ?>
                                <strong>Contact outcome unknown</strong>
                            <?php elseif (!empty($contact['last_attempt'])): ?>
                                <strong>No confirmed contact</strong>
                            <?php else: ?>
                                <strong>No contact recorded</strong>
                            <?php endif; ?>
                            <?php if (!empty($contact['last_attempt'])): ?>
                                <br /><small>Last attempt · Voicemail left, <?php $this->_(date('j M Y', strtotime($contact['last_attempt']))); ?></small>
                            <?php endif; ?>
                            <?php if (!empty($contact['last_unclassified']) &&
                                (empty($contact['last_contact']) || $contact['last_unclassified'] > $contact['last_contact'])): ?>
                                <br /><small>Contact log · <?php $this->_($contact['unclassified_type']); ?>, <?php $this->_(date('j M Y', strtotime($contact['last_unclassified']))); ?> (outcome unknown)</small>
                            <?php endif; ?>
                            <?php if (!empty($contact['last_activity'])): ?>
                                <br /><small>Last recorded activity · <?php $this->_(date('j M Y', strtotime($contact['last_activity']))); ?></small>
                            <?php else: ?><br /><small>No activity recorded</small><?php endif; ?>
                        </td>
                        <td>
                            <?php if ($row['evidence_labels']): ?>
                                <ul><?php foreach ($row['evidence_labels'] as $label): ?><li><?php $this->_($label); ?></li><?php endforeach; ?></ul>
                            <?php endif; ?>
                            <?php if ($row['unconfirmed']): ?>
                                <small>Unconfirmed requirements · <?php $this->_(implode(', ', $row['unconfirmed'])); ?></small><br />
                            <?php elseif (!$row['evidence_labels']): ?><small>Review profile for experience</small><br /><?php endif; ?>
                            <?php if ($row['key_skills']): ?>
                                <small>Profile skills · <?php $this->_(CandidateMatchCriteria::clean($row['key_skills'], 155)); ?></small>
                            <?php endif; ?>
                        </td>
                        <td><strong><?php echo (int) $row['score']; ?></strong><br /><small><?php $this->_($row['label']); ?></small></td>
                        <td>
                            <?php if ($row['pipeline_status'] !== null): ?>
                                <span class="candidate-discovery-pipeline-confirmed"><span aria-hidden="true">&#10003;</span> In pipeline</span>
                                <?php if ($row['pipeline_status'] !== '' && $row['pipeline_status'] !== 'In pipeline'): ?>
                                    <br /><small><?php $this->_($row['pipeline_status']); ?></small>
                                <?php endif; ?>
                            <?php elseif ($this->pipelineToken !== ''): ?>
                                <form action="<?php $this->_($index . '?m=joborders&a=addDiscoveredCandidate'); ?>" method="post"
                                    class="candidate-discovery-pipeline-form">
                                    <input type="hidden" name="jobOrderID" value="<?php echo $jobID; ?>" />
                                    <input type="hidden" name="candidateID" value="<?php echo (int) $row['candidate_id']; ?>" />
                                    <input type="hidden" name="csrfToken" value="<?php $this->_($this->pipelineToken); ?>" />
                                    <input type="hidden" name="page" value="<?php echo (int) $matches['page']; ?>" />
                                    <?php foreach ($formCriteria as $key => $value): ?>
                                        <input type="hidden" name="<?php $this->_($key); ?>" value="<?php $this->_($value); ?>" />
                                    <?php endforeach; ?>
                                    <button class="btn btn-sm btn-outline-primary candidate-discovery-pipeline-button" type="submit" autocomplete="off"<?php
                                        if ($candidateID === $feedbackCandidateID): ?> aria-describedby="discovery-pipeline-feedback"<?php endif; ?>>Add to pipeline</button>
                                    <span class="candidate-discovery-pipeline-progress" role="status"></span>
                                </form>
                            <?php else: ?><small>Outside pipeline</small><?php endif; ?>
                            <?php if ($candidateID === $feedbackCandidateID): ?>
                                <p id="discovery-pipeline-feedback" class="candidate-discovery-pipeline-feedback" role="<?php echo $feedback['error'] ? 'alert' : 'status'; ?>"
                                    tabindex="-1"><?php $this->_($feedback['text']); ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if ($matches['pages'] > 1): ?>
                <p class="candidate-discovery-actions">
                    <?php if ($matches['page'] > 1): ?>
                        <a rel="prev" href="<?php $this->_($index . '?' . http_build_query($query + array('page' => $matches['page'] - 1), '', '&')); ?>">Previous</a>
                    <?php endif; ?>
                    Page <?php echo (int) $matches['page']; ?> of <?php echo (int) $matches['pages']; ?>
                    <?php if ($matches['page'] < $matches['pages']): ?>
                        <a rel="next" href="<?php $this->_($index . '?' . http_build_query($query + array('page' => $matches['page'] + 1), '', '&')); ?>">Next</a>
                    <?php endif; ?>
                </p>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
</main>
<script type="text/javascript">
(function () {
    var pendingButton = null;
    var forms = document.querySelectorAll('.candidate-discovery-pipeline-form');

    function submitCandidate(event) {
        if (pendingButton) {
            event.preventDefault();
            return;
        }

        pendingButton = this.querySelector('button[type="submit"]');
        var progress = this.querySelector('.candidate-discovery-pipeline-progress');
        pendingButton.style.minWidth = pendingButton.offsetWidth + 'px';
        pendingButton.textContent = 'Adding...';
        pendingButton.disabled = true;
        progress.textContent = 'Adding candidate to pipeline.';
    }

    for (var i = 0; i < forms.length; i++) {
        forms[i].addEventListener('submit', submitCandidate);
    }

    window.addEventListener('pageshow', function (event) {
        if (event.persisted && pendingButton) {
            // Re-read the relationship if Back restores the form from before the POST.
            window.location.reload();
            return;
        }

        var feedback = document.querySelector('[aria-describedby="discovery-pipeline-feedback"]')
            || document.querySelector('.candidate-discovery-pipeline-feedback');
        if (feedback) {
            feedback.focus();
        }
    });
}());
</script>
<?php TemplateUtility::printFooter(); ?>
