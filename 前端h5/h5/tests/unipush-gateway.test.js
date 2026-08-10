'use strict'

const assert = require('node:assert/strict')
const crypto = require('node:crypto')
const fs = require('node:fs')
const path = require('node:path')
const test = require('node:test')

const gatewayModule = require('../uniCloud-aliyun/cloudfunctions/chat-push/index.js')
const { createGateway, createMemoryIdempotencyStore, extractInvalidClientIds } = gatewayModule.__test

const config = {
	appId: '__UNI__200F612',
	secret: '0123456789abcdef0123456789abcdef',
	allowedClockSkewSeconds: 300
}

function signedEvent(payload, timestamp = 1700000000, secret = config.secret) {
	const body = JSON.stringify(payload)
	const signature = crypto.createHmac('sha256', secret)
		.update(String(timestamp) + '.' + body)
		.digest('hex')
	return {
		body,
		headers: {
			'X-Push-Timestamp': String(timestamp),
			'X-Push-Signature': signature
		}
	}
}

function payload() {
	return {
		push_clientid: ['cid-1'],
		title: 'Alice',
		content: 'Hello',
		payload: {
			scene: 'chat',
			from_id: 101,
			chat_user_id: 101,
			message_id: 9001
		},
		force_notification: true,
		request_id: '1234567890abcdef1234567890abcdef',
		group_name: 'chat_message'
	}
}

test('valid signed request sends a notification with stable id', async () => {
	let sentMessage = null
	const handler = createGateway(config, {
		async sendMessage(message) {
			sentMessage = message
			return { errCode: 0, taskId: 'task-1' }
		}
	}, () => 1700000000)

	const result = await handler(signedEvent(payload()))
	assert.equal(result.success, true)
	assert.equal(result.code, 0)
	assert.equal(sentMessage.force_notification, true)
	assert.equal(sentMessage.request_id, '1234567890abcdef1234567890abcdef')
	assert.deepEqual(sentMessage.push_clientid, ['cid-1'])
})

test('invalid signature is rejected before push', async () => {
	let calls = 0
	const handler = createGateway(config, {
		async sendMessage() {
			calls++
			return { errCode: 0 }
		}
	}, () => 1700000000)

	const result = await handler(signedEvent(payload(), 1700000000, 'wrong-secret-wrong-secret'))
	assert.equal(result.success, false)
	assert.match(result.message, /signature invalid/)
	assert.equal(calls, 0)
})

test('expired request is rejected', async () => {
	const handler = createGateway(config, {
		async sendMessage() {
			throw new Error('must not run')
		}
	}, () => 1700001000)

	const result = await handler(signedEvent(payload(), 1700000000))
	assert.equal(result.success, false)
	assert.match(result.message, /timestamp expired/)
})

test('oversized payload is rejected', async () => {
	const input = payload()
	input.payload.content = 'x'.repeat(900)
	const handler = createGateway(config, {
		async sendMessage() {
			throw new Error('must not run')
		}
	}, () => 1700000000)

	const result = await handler(signedEvent(input))
	assert.equal(result.success, false)
	assert.match(result.message, /smaller than 800 bytes/)
})

test('foreground delivery remains a pass-through message', async () => {
	let sentMessage = null
	const input = payload()
	input.force_notification = false
	const handler = createGateway(config, {
		async sendMessage(message) {
			sentMessage = message
			return { errCode: 0 }
		}
	}, () => 1700000000)

	const result = await handler(signedEvent(input))
	assert.equal(result.success, true)
	assert.equal(sentMessage.force_notification, false)
})

test('successful retry returns the stored result without sending twice', async () => {
	const sent = []
	const input = payload()
	delete input.request_id
	const store = createMemoryIdempotencyStore()
	const handler = createGateway(config, {
		async sendMessage(message) {
			sent.push(message.request_id)
			return { errCode: 0 }
		}
	}, () => 1700000000, store)

	const first = await handler(signedEvent(input))
	const second = await handler(signedEvent(input))
	assert.equal(sent.length, 1)
	assert.deepEqual(second, first)
	assert.match(sent[0], /^[a-f0-9]{32}$/)
})

test('concurrent duplicate is rejected while the first request owns the lease', async () => {
	let releasePush
	let calls = 0
	const pushStarted = new Promise(resolve => {
		releasePush = resolve
	})
	let finishPush
	const pushFinished = new Promise(resolve => {
		finishPush = resolve
	})
	const handler = createGateway(config, {
		async sendMessage() {
			calls++
			releasePush()
			await pushFinished
			return { errCode: 0, taskId: 'task-concurrent' }
		}
	}, () => 1700000000, createMemoryIdempotencyStore())

	const firstPromise = handler(signedEvent(payload()))
	await pushStarted
	const duplicate = await handler(signedEvent(payload()))
	assert.equal(duplicate.success, false)
	assert.equal(duplicate.code, 202)
	assert.equal(calls, 1)
	finishPush()
	assert.equal((await firstPromise).success, true)
})

test('failed push releases the idempotency key for a later retry', async () => {
	let calls = 0
	const handler = createGateway(config, {
		async sendMessage() {
			calls++
			if (calls === 1) throw new Error('temporary provider failure')
			return { errCode: 0, taskId: 'task-retry' }
		}
	}, () => 1700000000, createMemoryIdempotencyStore())

	assert.equal((await handler(signedEvent(payload()))).code, 503)
	assert.equal((await handler(signedEvent(payload()))).success, true)
	assert.equal(calls, 2)
})

test('signed health check verifies the gateway without sending a notification', async () => {
	let calls = 0
	const handler = createGateway(config, {
		async sendMessage() {
			calls++
			return { errCode: 0 }
		}
	}, () => 1700000000)

	const result = await handler(signedEvent({
		action: 'health',
		request_id: 'health_1234567890abcdef12345678'
	}))
	assert.equal(result.success, true)
	assert.equal(result.code, 0)
	assert.equal(calls, 0)
})

test('push provider exceptions are marked retryable by the gateway', async () => {
	const handler = createGateway(config, {
		async sendMessage() {
			throw new Error('temporary provider failure')
		}
	}, () => 1700000000)

	const result = await handler(signedEvent(payload()))
	assert.equal(result.success, false)
	assert.equal(result.code, 503)
	assert.match(result.message, /temporary provider failure/)
})

test('invalid client ids are normalized from provider results', () => {
	const result = {
		data: {
			invalidCidList: ['cid-dead', 'cid-dead', 'cid-old']
		}
	}
	assert.deepEqual(extractInvalidClientIds(result), ['cid-dead', 'cid-old'])
})

test('chat delivery suppresses forced notifications while the app is foreground', () => {
	const projectRoot = path.resolve(__dirname, '..')
	const deliverySource = fs.readFileSync(path.join(
		projectRoot,
		'..',
		'..',
		'后端+数据库 (1)',
		'haiwaishejiao',
		'tony.windwardasia.com',
		'app',
		'Service',
		'ChatDeliveryService.php'
	), 'utf8')
	const uniPushSource = fs.readFileSync(path.join(
		projectRoot,
		'..',
		'..',
		'后端+数据库 (1)',
		'haiwaishejiao',
		'tony.windwardasia.com',
		'app',
		'Service',
		'UniPushService.php'
	), 'utf8')
	const pushSource = fs.readFileSync(path.join(projectRoot, 'common', 'push.js'), 'utf8')

	assert.match(deliverySource, /\$forceNotification = \$this->shouldForceNotification\(/)
	assert.match(deliverySource, /realtime_not_accepted/)
	assert.match(uniPushSource, /notificationClientIds\(\$toUserId, \$clientIds\)/)
	assert.match(uniPushSource, /push_device_state:/)
	assert.match(uniPushSource, /push_app_state:/)
	assert.match(uniPushSource, /return \$state !== 'foreground'/)
	assert.doesNotMatch(pushSource, /maybeCreateLocalNotification/)
	assert.match(pushSource, /const hasUniPushHandler = typeof uni\.onPushMessage === 'function'/)
	assert.match(pushSource, /if \(!hasUniPushHandler && typeof plus !== 'undefined'/)

	const dedupPosition = pushSource.indexOf('state.recentForegroundKeys[key] = now')
	const currentChatPosition = pushSource.indexOf('if (isCurrentChat(message))', dedupPosition)
	assert.ok(dedupPosition >= 0 && currentChatPosition > dedupPosition)
})

test('push device lifecycle uses database authority and verified readiness', () => {
	const projectRoot = path.resolve(__dirname, '..')
	const backendRoot = path.join(projectRoot, '..', '..', '后端+数据库 (1)', 'haiwaishejiao', 'tony.windwardasia.com')
	const serviceSource = fs.readFileSync(path.join(backendRoot, 'app', 'Service', 'UniPushService.php'), 'utf8')
	const statusSource = fs.readFileSync(path.join(backendRoot, 'app', 'Controller', 'UserController.php'), 'utf8')
	const pushSource = fs.readFileSync(path.join(projectRoot, 'common', 'push.js'), 'utf8')
	const gatewaySource = fs.readFileSync(path.join(projectRoot, 'uniCloud-aliyun', 'cloudfunctions', 'chat-push', 'index.js'), 'utf8')

	const getClientIdsSource = serviceSource.slice(
		serviceSource.indexOf('private function getClientIds'),
		serviceSource.indexOf('public function gatewayStatus')
	)
	assert.doesNotMatch(getClientIdsSource, /hGetAll/)
	assert.match(serviceSource, /gateway_permanent_error/)
	assert.match(statusSource, /'ready' => \$currentClientBound && \$gatewayReachable/)
	assert.match(pushSource, /reject\(new Error\('push client id is unavailable'\)\)/)
	assert.doesNotMatch(pushSource, /unbind_push_client[\s\S]{0,180}\.catch\(\(\) => \{\}\)/)
	assert.match(gatewaySource, /process\.env\.APP_ID/)
	assert.doesNotMatch(gatewaySource, /process\.env\.UNI_APP_ID/)
})
