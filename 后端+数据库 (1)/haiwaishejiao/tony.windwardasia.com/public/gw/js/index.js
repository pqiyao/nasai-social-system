const baseUrl = 'https://hwsj-api.jiangkukeji.cn'
const header = document.getElementsByTagName('header')[0]
const img = document.querySelectorAll('.swiper-slide img')
const content = document.querySelectorAll('.content')
const downloads = document.querySelectorAll('.download')
const settle = document.getElementById('settle')
const p = Array.from(content).map((item) => {
  return item.querySelectorAll('p, h1')
})
const windowInfo = {
  height: window.innerHeight,
  width: window.innerWidth
}
let scrolling = false
let scrollIndex = 0
let oldIndex = -1
let _touchY = 0
let touchY = 0
const sending = []

getUrl()

// 获取地址
function getUrl() {
  ajax('/index/get_down_url', {}, 'POST', false).then((res) => {
    console.log(res)
    downloads.forEach((item) => {
      item.setAttribute('href', res[item.dataset.type])
    })
    settle.setAttribute('href', res.settle_in_url)
  })
}

// 发送请求
function ajax(url, data = {}, method = 'POST', showLoading = true) {
  if (sending.includes(url)) {
    Qmsg.warning('请勿重复点击！')
    return
  }
  sending.push(url)
  if (showLoading) {
    Qmsg.loading('请稍后...')
  }
  const formData = new FormData()
  Object.keys(data).forEach((key) => {
    formData.append(key, data[key])
  })
  return fetch(baseUrl + url, {
    method,
    // headers: {
    //   'Content-Type': 'application/json'
    // },
    // body: JSON.stringify(data)
    body: formData
  })
    .finally(() => {
      const idx = sending.indexOf(url)
      if (idx > -1) {
        sending.splice(idx, 1)
      }
    })
    .catch(async (err) => {
      Qmsg.closeAll()
      Qmsg.error(err.message || err.msg || '请求失败，请稍后重试！')
      return Promise.reject(err)
    })
    .then(async (res) => {
      Qmsg.closeAll()
      const { code, data, msg } = await res.json()
      if (code === '1') {
        return data
      } else {
        Qmsg.error(msg || '操作失败，请稍后重试！')
        return Promise.reject(res)
      }
    })
}
