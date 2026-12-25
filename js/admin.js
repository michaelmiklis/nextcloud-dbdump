// SPDX-License-Identifier: AGPL-3.0-or-later
document.addEventListener('DOMContentLoaded', () => {
	const form = document.getElementById('dbdump-form')
	if (!form) {
		return
	}
	const message = document.getElementById('dbdump-message')
	const value = (id) => document.getElementById(id).value

	const show = (text, isError) => {
		message.textContent = text
		message.classList.toggle('dbdump-error', isError)
	}

	const post = async (path, data) => {
		show('', false)
		try {
			const response = await fetch(OC.generateUrl('/apps/dbdump' + path), {
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					Accept: 'application/json',
					requesttoken: OC.requestToken,
				},
				body: JSON.stringify(data),
			})
			const body = await response.json()
			show(body.message || t('dbdump', 'The request failed.'), !response.ok)
		} catch (e) {
			show(t('dbdump', 'The request failed.'), true)
		}
	}

	form.addEventListener('submit', (event) => {
		event.preventDefault()
		OC.PasswordConfirmation.requirePasswordConfirmation(() => post('/settings', {
			directory: value('dbdump-directory'),
			retention: Number(value('dbdump-retention')),
			intervalHours: Number(value('dbdump-interval')),
			method: value('dbdump-method'),
		}), {}, () => {})
	})

	document.getElementById('dbdump-run').addEventListener('click', () => post('/run', {}))
})
