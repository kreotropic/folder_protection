import { getCanonicalLocale, translate, translatePlural } from '@nextcloud/l10n'

// Every string from these helpers ends up in Vue text interpolation, which escapes it
// already. The library defaults (escape + sanitize) would show "R&amp;D" for a folder
// named "R&D", so both are switched off here.
const OPTIONS = { escape: false, sanitize: false }

/**
 * Translate a string, replacing {placeholders} with the given values.
 *
 * @param {string} app the app id
 * @param {string} text the English source string
 * @param {object} vars placeholder values
 * @return {string}
 */
export function t(app, text, vars = {}) {
	return translate(app, text, vars, undefined, OPTIONS)
}

/**
 * Translate a string with a singular and a plural form; %n becomes the count.
 *
 * @param {string} app the app id
 * @param {string} singular the English singular form
 * @param {string} plural the English plural form
 * @param {number} count the number that picks the form
 * @param {object} vars placeholder values
 * @return {string}
 */
export function n(app, singular, plural, count, vars = {}) {
	return translatePlural(app, singular, plural, count, vars, OPTIONS)
}

/**
 * Date and time without seconds, in the user's Nextcloud locale.
 *
 * @param {number} timestamp Unix timestamp in seconds
 * @return {string}
 */
export function formatDateTime(timestamp) {
	return new Date(timestamp * 1000).toLocaleString(getCanonicalLocale(), { dateStyle: 'short', timeStyle: 'short' })
}

/**
 * Translated message for a failed protect, unprotect or update-reason request. The API
 * answers in English, with exception text on a 500, so its message is never shown.
 *
 * @param {Error} error the axios error, or an Error for a 200 without success
 * @param {string} fallback message for any other failure
 * @return {string}
 */
export function protectionErrorMessage(error, fallback) {
	const status = error?.response?.status
	if (status === 400) {
		return t('folder_protection', 'This folder is already protected.')
	}
	if (status === 404) {
		return t('folder_protection', 'This protection no longer exists.')
	}
	return fallback
}
