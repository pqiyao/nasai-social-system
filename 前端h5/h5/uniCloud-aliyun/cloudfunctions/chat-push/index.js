'use strict'

const crypto = require('crypto')

function parseJsonEnv(name) {
	const raw = String(process.env[name] || '').trim()
	if (!raw) return undefined
	try {
		const value = JSON.parse(raw)
		return value && typeof value === 'object' && !Array.isArray(value) ? value : undefined
	} catch (error) {
		return undefined
	}
}

function loadConfig() {
	return {
		appId: String(process.env.APP_ID || '__UNI__200F612').trim(),
		secret: String(process.env.UNIPUSH_WEBHOOK_SECRET || '').trim(),
		allowedClockSkewSeconds: Number(process.env.UNIPUSH_ALLOWED_CLOCK_SKEW_SECONDS || 300),
		idempotencyLeaseSeconds: Number(process.env.UNIPUSH_IDEMPOTENCY_LEASE_SECONDS || 60),
		idempotencyTtlSeconds: Number(process.env.UNIPUSH_IDEMPOTENCY_TTL_SECONDS || 604800),
		category: parseJsonEnv('UNIPUSH_CATEGORY_JSON'),
		options: parseJsonEnv('UNIPUSH_OPTIONS_JSON'),
		sound: String(process.env.UNIPUSH_SOUND || '').trim() || undefined
	}
}

function normalizeRecord(result) {
	const records = result && result.data
	return Array.isArray(records) && records.length ? records[0] : null
}

function updatedCount(result) {
	return Number(result && (result.updated !== undefined ? result.updated : result.affectedDocs)) || 0
}

function createUniCloudIdempotencyStore(database, options = {}) {
	const collection = database.collection('chat_push_idempotency')
	const command = database.command
	const leaseSeconds = Math.max(10, Number(options.leaseSeconds) || 60)
	const ttlSeconds = Math.max(3600, Number(options.ttlSeconds) || 604800)

	return {
		async claim(requestId, now) {
			const record = {
				_id: requestId,
				status: 'processing',
				revision: 1,
				attempts: 1,
				lease_until: now + leaseSeconds,
				expires_at: now + ttlSeconds,
				created_at: now,
				updated_at: now
			}
			try {
				await collection.add(record)
				return { acquired: true }
			} catch (error) {
				const existing = normalizeRecord(await collection.doc(requestId).get())
				if (!existing) throw error
				if (existing.status === 'sent') {
					return { acquired: false, status: 'sent', response: existing.response }
				}
				if (existing.status === 'processing' && Number(existing.lease_until || 0) > now) {
					return { acquired: false, status: 'processing' }
				}

				const revision = Number(existing.revision || 0)
				const result = await collection.where({
					_id: requestId,
					revision,
					status: existing.status
				}).update({
					status: 'processing',
					revision: command.inc(1),
					attempts: command.inc(1),
					lease_until: now + leaseSeconds,
					expires_at: now + ttlSeconds,
					last_error: '',
					updated_at: now
				})
				return updatedCount(result) === 1
					? { acquired: true }
					: { acquired: false, status: 'processing' }
			}
		},

		async markSent(requestId, response, now) {
			await collection.doc(requestId).update({
				status: 'sent',
				response,
				lease_until: 0,
				expires_at: now + ttlSeconds,
				updated_at: now
			})
		},

		async markFailed(requestId, error, now) {
			await collection.doc(requestId).update({
				status: 'failed',
				last_error: trimText(error && error.message ? error.message : error, 1000),
				lease_until: 0,
				expires_at: now + ttlSeconds,
				updated_at: now
			})
		}
	}
}

function createMemoryIdempotencyStore(options = {}) {
	const records = new Map()
	const leaseSeconds = Math.max(10, Number(options.leaseSeconds) || 60)
	return {
		async claim(requestId, now) {
			const record = records.get(requestId)
			if (record && record.status === 'sent') {
				return { acquired: false, status: 'sent', response: record.response }
			}
			if (record && record.status === 'processing' && record.leaseUntil > now) {
				return { acquired: false, status: 'processing' }
			}
			records.set(requestId, { status: 'processing', leaseUntil: now + leaseSeconds })
			return { acquired: true }
		},
		async markSent(requestId, response) {
			records.set(requestId, { status: 'sent', response, leaseUntil: 0 })
		},
		async markFailed(requestId, error) {
			records.set(requestId, { status: 'failed', error: String(error || ''), leaseUntil: 0 })
		}
	}
}

function normalizeHeaders(headers) {
	const normalized = {}
	Object.keys(headers || {}).forEach(key => {
		normalized[String(key).toLowerCase()] = String(headers[key] || '')
	})
	return normalized
}

function requestBody(event) {
	if (typeof event.body === 'string') {
		return event.isBase64Encoded
			? Buffer.from(event.body, 'base64').toString('utf8')
			: event.body
	}
	if (typeof event.rawBody === 'string') {
		return event.rawBody
	}
	if (event.body && typeof event.body === 'object') {
		return JSON.stringify(event.body)
	}
	return JSON.stringify(event || {})
}

function safeEqual(left, right) {
	const leftBuffer = Buffer.from(String(left || ''), 'utf8')
	const rightBuffer = Buffer.from(String(right || ''), 'utf8')
	return leftBuffer.length === rightBuffer.length && crypto.timingSafeEqual(leftBuffer, rightBuffer)
}

function trimText(value, maxLength) {
	return Array.from(String(value || '').replace(/\s+/g, ' ').trim()).slice(0, maxLength).join('')
}

function validateClientIds(value) {
	const values = Array.isArray(value) ? value : [value]
	const clientIds = Array.from(new Set(values.map(item => String(item || '').trim()).filter(Boolean)))
	if (!clientIds.length) throw new Error('push_clientid is required')
	if (clientIds.length > 1000) throw new Error('push_clientid exceeds 1000 devices')
	return clientIds
}

function validatePayload(payload) {
	if (!payload || typeof payload !== 'object' || Array.isArray(payload)) {
		throw new Error('payload must be an object')
	}
	if (Buffer.byteLength(JSON.stringify(payload), 'utf8') >= 800) {
		throw new Error('payload must be smaller than 800 bytes')
	}
	return payload
}

function requestIdFor(input, clientIds) {
	const supplied = String(input.request_id || '').trim()
	if (/^[A-Za-z0-9_-]{10,32}$/.test(supplied)) return supplied
	return crypto.createHash('sha256')
		.update(JSON.stringify([clientIds, input.payload || {}, input.title || '', input.content || '']))
		.digest('hex')
		.slice(0, 32)
}

function extractInvalidClientIds(result) {
	const values = []
	const invalidKeys = new Set([
		'invalidcid',
		'invalidcids',
		'invalidcidlist',
		'invalidclientid',
		'invalidclientids',
		'invalidclientidlist',
		'unregisteredcid',
		'unregisteredcids',
		'unregisteredcidlist'
	])
	const append = value => {
		const items = Array.isArray(value) ? value : String(value || '').split(/[\s,]+/)
		items.forEach(item => {
			const clientId = String(item || '').trim()
			if (clientId) values.push(clientId)
		})
	}
	const walk = value => {
		if (!value || typeof value !== 'object') return
		Object.keys(value).forEach(key => {
			const child = value[key]
			const normalizedKey = String(key).replace(/[^a-z0-9]/gi, '').toLowerCase()
			if (invalidKeys.has(normalizedKey)) {
				append(child)
				return
			}
			walk(child)
		})
	}
	walk(result)
	return Array.from(new Set(values))
}

function buildPushMessage(input, config) {
	const clientIds = validateClientIds(input.push_clientid)
	const title = trimText(input.title, 20)
	const content = trimText(input.content, 50)
	if (!title || !content) throw new Error('title and content are required')

	const message = {
		push_clientid: clientIds,
		title,
		content,
		payload: validatePayload(input.payload),
		force_notification: Boolean(input.force_notification),
		badge: input.badge || '+1',
		request_id: requestIdFor(input, clientIds),
		group_name: trimText(input.group_name || 'chat_message', 100)
	}
	if (config.category && Object.keys(config.category).length) message.category = config.category
	if (config.options && Object.keys(config.options).length) message.options = config.options
	if (config.sound) message.sound = config.sound
	return message
}

function createGateway(config, pushManager, nowSeconds = () => Math.floor(Date.now() / 1000), idempotencyStore = createMemoryIdempotencyStore()) {
	return async function handle(event) {
		let message
		try {
			if (!config.appId || !config.secret || config.secret.length < 16) {
				throw new Error('uniPush gateway configuration is incomplete')
			}

			const headers = normalizeHeaders(event.headers || (event.httpInfo && event.httpInfo.headers) || {})
			const timestamp = Number(headers['x-push-timestamp'] || 0)
			const signature = headers['x-push-signature'] || ''
			const rawBody = requestBody(event)
			const skew = Math.abs(nowSeconds() - timestamp)
			if (!timestamp || skew > Math.max(30, config.allowedClockSkewSeconds || 300)) {
				throw new Error('push request timestamp expired')
			}

			const expected = crypto.createHmac('sha256', config.secret)
				.update(String(timestamp) + '.' + rawBody)
				.digest('hex')
			if (!safeEqual(signature, expected)) throw new Error('push request signature invalid')

			const input = JSON.parse(rawBody)
			if (input && input.action === 'health') {
				return {
					success: true,
					code: 0,
					message: 'ok',
					request_id: requestIdFor(input, [])
				}
			}
			message = buildPushMessage(input, config)
		} catch (error) {
			return {
				success: false,
				code: 400,
				message: String(error && error.message ? error.message : error)
			}
		}

		let claim
		try {
			claim = await idempotencyStore.claim(message.request_id, nowSeconds())
			if (!claim.acquired) {
				if (claim.status === 'sent' && claim.response) return claim.response
				return {
					success: false,
					code: 202,
					message: 'push request is already processing',
					request_id: message.request_id
				}
			}
		} catch (error) {
			return {
				success: false,
				code: 503,
				message: 'push idempotency store unavailable: ' + String(error && error.message ? error.message : error),
				request_id: message.request_id
			}
		}

		let result
		try {
			result = await pushManager.sendMessage(message)
		} catch (error) {
			try {
				await idempotencyStore.markFailed(message.request_id, error, nowSeconds())
			} catch (storeError) {
				return {
					success: false,
					code: 503,
					message: 'push failed and idempotency state update failed: ' + String(storeError && storeError.message ? storeError.message : storeError),
					request_id: message.request_id
				}
			}
			return {
				success: false,
				code: 503,
				message: String(error && error.message ? error.message : error),
				request_id: message.request_id
			}
		}

		const errCode = Number(result && (result.errCode !== undefined ? result.errCode : result.code))
		const success = errCode === 0
		const response = {
			success,
			code: success ? 0 : 502,
			message: success ? 'ok' : String((result && (result.errMsg || result.message)) || 'uniPush rejected message'),
			data: result,
			invalid_clientids: extractInvalidClientIds(result),
			request_id: message.request_id
		}
		try {
			if (success) {
				await idempotencyStore.markSent(message.request_id, response, nowSeconds())
			} else {
				await idempotencyStore.markFailed(message.request_id, new Error(response.message), nowSeconds())
			}
		} catch (error) {
			return {
				success: false,
				code: 503,
				message: 'push idempotency state update failed: ' + String(error && error.message ? error.message : error),
				request_id: message.request_id
			}
		}
		return response
	}
}

exports.main = async (event) => {
	const config = loadConfig()
	const pushManager = uniCloud.getPushManager({ appId: config.appId })
	const idempotencyStore = createUniCloudIdempotencyStore(uniCloud.database(), {
		leaseSeconds: config.idempotencyLeaseSeconds,
		ttlSeconds: config.idempotencyTtlSeconds
	})
	return createGateway(config, pushManager, undefined, idempotencyStore)(event || {})
}

exports.__test = {
	buildPushMessage,
	createGateway,
	createMemoryIdempotencyStore,
	createUniCloudIdempotencyStore,
	extractInvalidClientIds,
	requestBody,
	safeEqual
}
