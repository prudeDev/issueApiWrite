<?php

/**
 * @file plugins/generic/issueApiWrite/api/v1/submissions/ArticleMetadataController.inc.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @class ArticleMetadataController
 * @ingroup plugins_generic_issueApiWrite
 *
 * @brief Read and edit the metadata of an article's current publication:
 *        titles, abstract, keywords, pages, license, references, DOI,
 *        funders and Crossmark updates.
 *
 *        Authorization (manager role + journal) is enforced by the core
 *        PKPSubmissionHandler before these methods run.
 */

import('classes.core.Services');
import('plugins.generic.issueApiWrite.classes.IssueApiWriteDoi');
import('plugins.generic.issueApiWrite.classes.IssueApiWriteSchema');
import('plugins.generic.issueApiWrite.classes.IssueApiWriteJson');

class ArticleMetadataController {

	/** Multilingual string fields of a publication the API accepts. */
	const LOCALIZED = array('title', 'subtitle', 'prefix', 'abstract', 'coverage', 'rights', 'source', 'type', 'copyrightHolder');

	/** Controlled-vocabulary fields: { locale: [terms] }. */
	const VOCAB = array('keywords', 'subjects', 'disciplines', 'supportingAgencies', 'languages');

	/** Plain publication fields the API accepts. */
	const SCALAR = array('pages', 'datePublished', 'licenseUrl', 'copyrightYear', 'citationsRaw', 'sectionId');

	/**
	 * GET /submissions/articles/{submissionId}
	 */
	public function getArticle($slimRequest, $response, $args) {
		$request = Application::get()->getRequest();
		$submission = $this->contextSubmission($args['submissionId'], $request->getContext());
		if (!$submission) {
			return $response->withStatus(404)->withJsonError('api.404.resourceNotFound');
		}
		return $response->withJson($this->articleProps($submission, $request), 200);
	}

	/**
	 * PUT /submissions/articles/{submissionId}
	 *
	 * Edits the current publication. Only the fields sent change.
	 *   title, subtitle, abstract, …   string | { locale: string }
	 *   keywords, subjects, …          [terms] | { locale: [terms] }
	 *   pages, datePublished (YYYY-MM-DD), licenseUrl, copyrightYear,
	 *   citationsRaw (one reference per line), sectionId, doi
	 *   funders           [ { name, funderId, awards } ]
	 *   crossmarkUpdates  [ { type, doi, date } ]
	 *
	 * A published article is locked, as in the editorial UI.
	 */
	public function updateArticle($slimRequest, $response, $args) {
		$request = Application::get()->getRequest();
		$context = $request->getContext();
		$submission = $this->contextSubmission($args['submissionId'], $context);
		if (!$submission) {
			return $response->withStatus(404)->withJsonError('api.404.resourceNotFound');
		}
		$publication = $submission->getCurrentPublication();
		if ((int) $publication->getData('status') === STATUS_PUBLISHED) {
			return $response->withStatus(409)->withJson(array(
				'error' => 'plugins.generic.issueApiWrite.article.published',
				'errorMessage' => __('plugins.generic.issueApiWrite.article.published'),
			));
		}

		if ($invalid = IssueApiWriteJson::invalid($slimRequest, $response)) return $invalid;
		$params = (array) $slimRequest->getParsedBody();
		$locale = $submission->getData('locale') ?: $context->getPrimaryLocale();
		$errors = array();
		$props = self::readProps($params, $locale, $errors);

		if (isset($props['sectionId']) && !DAORegistry::getDAO('SectionDAO')->getById($props['sectionId'], $context->getId())) {
			$errors['sectionId'] = array(__('plugins.generic.issueApiWrite.article.section'));
		}
		if (IssueApiWriteDoi::requested($params)) {
			$doiError = IssueApiWriteDoi::validate($params['doi'], $context->getId(), IssueApiWriteDoi::get($publication));
			if ($doiError) $errors['doi'] = array($doiError);
		}
		if (!$errors && $props) {
			$coreErrors = Services::get('publication')->validate(
				VALIDATE_ACTION_EDIT, $props, $context->getSupportedSubmissionLocales(), $context->getPrimaryLocale()
			);
			if ($coreErrors) $errors = array_merge($errors, $coreErrors);
		}
		if ($errors) {
			return $response->withStatus(400)->withJson($errors);
		}

		if ($props) {
			Services::get('publication')->edit($publication, $props, $request);
		}
		if (IssueApiWriteDoi::requested($params)) {
			IssueApiWriteDoi::store(DAORegistry::getDAO('PublicationDAO'), $publication->getId(), $params['doi']);
		}

		$submission = Services::get('submission')->get($submission->getId());
		return $response->withJson($this->articleProps($submission, $request), 200);
	}

	/**
	 * Pick the publication fields out of the body.
	 *
	 * @return array props for the publication service
	 */
	public static function readProps($params, $locale, &$errors) {
		$props = array();
		foreach (self::LOCALIZED as $field) {
			if (!array_key_exists($field, $params)) continue;
			$value = $params[$field];
			$props[$field] = is_array($value) ? $value : ($value === null || $value === '' ? array() : array($locale => (string) $value));
		}
		foreach (self::VOCAB as $field) {
			if (!array_key_exists($field, $params)) continue;
			$value = $params[$field];
			if (!is_array($value)) {
				$errors[$field] = array(__('plugins.generic.issueApiWrite.article.list', array('name' => $field)));
				continue;
			}
			// A flat list belongs to the article's locale.
			if (empty($value) || array_key_exists(0, $value)) {
				$value = array($locale => array_values($value));
			}
			$props[$field] = $value;
		}
		foreach (self::SCALAR as $field) {
			if (array_key_exists($field, $params)) {
				$props[$field] = $params[$field] === '' ? null : $params[$field];
			}
		}

		if (isset($props['sectionId'])) {
			$props['sectionId'] = (int) $props['sectionId'];
		}
		if (isset($props['copyrightYear'])) {
			if (!preg_match('/^\d{4}$/', (string) $props['copyrightYear'])) {
				$errors['copyrightYear'] = array(__('plugins.generic.issueApiWrite.article.year'));
			}
			$props['copyrightYear'] = (int) $props['copyrightYear'];
		}
		if (isset($props['datePublished'])) {
			$date = DateTime::createFromFormat('Y-m-d', (string) $props['datePublished']);
			if (!$date || $date->format('Y-m-d') !== $props['datePublished']) {
				$errors['datePublished'] = array(__('plugins.generic.issueApiWrite.article.date'));
			}
		}
		if (isset($props['licenseUrl']) && !filter_var($props['licenseUrl'], FILTER_VALIDATE_URL)) {
			$errors['licenseUrl'] = array(__('validator.url'));
		}
		if (isset($props['pages'])) {
			$props['pages'] = trim((string) $props['pages']);
		}

		if (array_key_exists('funders', $params)) {
			$props['funders'] = IssueApiWriteSchema::readFunders($params['funders'], $fieldErrors);
			if ($fieldErrors) $errors['funders'] = $fieldErrors;
		}
		if (array_key_exists('crossmarkUpdates', $params)) {
			$props['crossmarkUpdates'] = IssueApiWriteSchema::readCrossmarkUpdates($params['crossmarkUpdates'], $fieldErrors);
			if ($fieldErrors) $errors['crossmarkUpdates'] = $fieldErrors;
		}
		return $props;
	}

	/**
	 * The article as the API returns it.
	 */
	protected function articleProps($submission, $request) {
		$publication = $submission->getCurrentPublication();
		$statusNames = array(
			STATUS_QUEUED => 'unpublished',
			STATUS_PUBLISHED => 'published',
			STATUS_DECLINED => 'declined',
			STATUS_SCHEDULED => 'scheduled',
		);
		$status = (int) $publication->getData('status');

		$data = array(
			'submissionId' => (int) $submission->getId(),
			'publicationId' => (int) $publication->getId(),
			'issueId' => $publication->getData('issueId') ? (int) $publication->getData('issueId') : null,
			'status' => isset($statusNames[$status]) ? $statusNames[$status] : $status,
			'locale' => $submission->getData('locale'),
			'doi' => IssueApiWriteDoi::get($publication),
			'urlPublished' => $request->getDispatcher()->url(
				$request, ROUTE_PAGE, null, 'article', 'view', array($submission->getBestId())
			),
		);
		foreach (array_merge(self::LOCALIZED, self::VOCAB, self::SCALAR, array('funders', 'crossmarkUpdates')) as $field) {
			$data[$field] = $publication->getData($field);
		}

		$authors = array();
		foreach ($publication->getData('authors') ?: array() as $author) {
			$authors[] = array(
				'id' => (int) $author->getId(),
				'givenName' => $author->getData('givenName'),
				'familyName' => $author->getData('familyName'),
				'orcid' => $author->getData('orcid'),
				'rorId' => $author->getData('rorId'),
				'creditRoles' => $author->getData('creditRoles'),
				'seq' => (int) $author->getData('seq'),
			);
		}
		$data['authors'] = $authors;

		$galleys = array();
		foreach ($publication->getData('galleys') ?: array() as $galley) {
			$galleys[] = array(
				'id' => (int) $galley->getId(),
				'label' => $galley->getLabel(),
				'remoteUrl' => $galley->getData('urlRemote'),
				'doi' => IssueApiWriteDoi::get($galley),
			);
		}
		$data['galleys'] = $galleys;

		return $data;
	}

	/**
	 * @return Submission|null the submission, only if it belongs to $context
	 */
	protected function contextSubmission($submissionId, $context) {
		$submission = $context ? Services::get('submission')->get((int) $submissionId) : null;
		return $submission && $submission->getData('contextId') == $context->getId() ? $submission : null;
	}
}
