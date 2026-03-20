const assert = require('assert')
const fs = require('fs')
const path = require('path')

const frontendRoot = path.resolve(__dirname, '..')
const projectRoot = path.resolve(frontendRoot, '..', '..')

function read(relativePath, root = frontendRoot) {
	return fs.readFileSync(path.resolve(root, relativePath), 'utf8')
}

const app = read('App.vue')
const updateService = read('common/appUpdate.js')
const updatePage = read('pages/system/app-update.vue')
const website = read('官网/app.js', projectRoot)
const routes = read('后端+数据库 (1)/haiwaishejiao/tony.windwardasia.com/config/routes.php', projectRoot)
const updateController = read('后端+数据库 (1)/haiwaishejiao/tony.windwardasia.com/app/Controller/AppUpdateController.php', projectRoot)
const promotionController = read('后端+数据库 (1)/haiwaishejiao/tony.windwardasia.com/app/Controller/PromotionController.php', projectRoot)

const tests = [
	['APP startup installs and schedules update checks', () => {
		assert.match(app, /appUpdate\.install\(\)/)
		assert.match(app, /appUpdate\.onAppShow\(\)/)
		assert.match(updateService, /function presentRequired\(rawRelease\)\s*\{\s*if \(!isNativeApp\(\)\) return Promise\.resolve\(false\)/)
	}],
	['client opens only HTTPS update URLs in the system browser', () => {
		assert.match(updateService, /\^https:\\\/\\\//)
		assert.match(updateService, /plus\.runtime\.openURL\(url/)
	}],
	['update page supports optional and forced flows', () => {
		assert.match(updatePage, /onBackPress\(event\)/)
		assert.match(updatePage, /if \(this\.isForce\) return true/)
		assert.match(updatePage, /appUpdate\.snooze\(this\.release\)/)
		assert.match(updatePage, /appUpdate\.ignore\(this\.release\)/)
		assert.match(updatePage, /@media screen and \(max-height: 600px\)/)
		assert.match(updatePage, /orientation: landscape/)
		assert.match(updatePage, /grid-template-columns:/)
	}],
	['failed checks retry and forced navigation has fallbacks', () => {
		assert.match(updateService, /FAILED_CHECK_RETRY_INTERVAL/)
		assert.match(updateService, /policy\.shouldScheduleCheck/)
		assert.match(updateService, /uni\.redirectTo/)
		assert.match(updateService, /uni\.reLaunch/)
	}],
	['website downloads through the tracked backend endpoint', () => {
		assert.match(website, /config\.androidDownloadEndpoint/)
		assert.match(website, /release_id/)
	}],
	['Hyperf accepts both API proxy path styles', () => {
		assert.match(routes, /Router::post\('\/pub\/app_update\/check'/)
		assert.match(routes, /Router::post\('\/api\/pub\/app_update\/check'/)
		assert.match(routes, /Router::get\('\/promo\/release'/)
		assert.match(routes, /Router::get\('\/api\/promo\/release'/)
	}],
	['service failures use real HTTP status codes', () => {
		assert.match(updateController, /withStatus\(503\)/)
		assert.match(updateController, /withStatus\(422\)/)
		assert.match(promotionController, /jsonResponse\(error\('Website release service unavailable'[\s\S]*503\)/)
		assert.match(promotionController, /withStatus\(\$status\)/)
	}]
]

tests.forEach(([name, run], index) => {
	run()
	console.log(`ok ${index + 1} - ${name}`)
})

console.log(`${tests.length}/${tests.length} APP update chain tests passed`)
