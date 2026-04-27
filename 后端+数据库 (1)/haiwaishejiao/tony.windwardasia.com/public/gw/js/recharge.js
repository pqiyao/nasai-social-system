const baseUrl = 'https://hwsj-api.jiangkukeji.cn'
const sending = []
const u = navigator.userAgent
const isH5 =
  /Android|iPhone|iPad|iPod|BlackBerry|webOS|Windows Phone|SymbianOS|IEMobile|Opera Mini/gi.test(
    u
  )
const isAndroid = u.indexOf('Android') > -1 || u.indexOf('Adr') > -1
const isIOS = /\(i[^;]+;( U;)? CPU.+Mac OS X/gi.test(u)
const isWX = /MicroMessenger/gi.test(u)
const downloads = document.querySelectorAll('.download')
const settle = document.getElementById('settle')
const goods = document.querySelector('.goods-list')
const vips = document.querySelector('.vip-list')
const dialog = document.querySelector('.dialog')
const loginBox = dialog.querySelector('.login-box')
const payBox = dialog.querySelector('.pay-box')
const smsInput = dialog.querySelector('.sms-input')
const passInput = dialog.querySelector('.pass-input')
const phone = document.getElementById('phone')
const pass = document.getElementById('pass')
const code = document.getElementById('code')
const loginBtn = document.querySelector('.login-btn')
const loginBtn1 = dialog.querySelector('.login-btn1')
const payBtn1 = dialog.querySelector('.pay-btn1')
const smsBtn = dialog.querySelector('#sms')
const notLogin = document.querySelector('.not-login')
const logined = document.querySelector('.logined')
const moneyBox = document.querySelectorAll('.money-box')
let message,
  timer,
  timer1,
  payType = 'wx',
  loginType = 'pass',
  vipPayMoney = 0,
  goodsPayMoney = 0,
  vipId = 0,
  goodsId = 0,
  buyType = 'vip',
  order_sn = ''

init()

// 初始化页面
function init() {
  getUrl()
  addEvents()
  getVipList()
  getGoodsList()

  // 微信浏览器隐藏支付宝支付
  if (isWX) {
    document.querySelector('.ali-pay').style.display = 'none'
  }

  // 登录信息初始化
  const token = localStorage.getItem('token')
  if (token) {
    const userinfo = JSON.parse(localStorage.getItem('userinfo') || 'null')
    handleLoginResult(userinfo)
  }
}

// 添加事件
function addEvents() {
  // 登录及退出登录
  loginBtn.addEventListener('click', handleClickLogin)

  // 切换充值类型
  const tabs = document.querySelector('.tabs')
  const tabItem = tabs.querySelectorAll('li')
  tabs.addEventListener('click', (e) => {
    const target = e.target
    if (target.tagName === 'LI') {
      let idx
      for (let i = 0; i < tabItem.length; i++) {
        tabItem[i].classList.remove('active')
        if (tabItem[i] === target) {
          idx = i
        }
      }
      target.classList.add('active')
      if (idx === 0) {
        goods.style.display = 'none'
        vips.style.display = 'grid'
        buyType = 'vip'
      } else {
        goods.style.display = 'grid'
        vips.style.display = 'none'
        buyType = 'goods'
      }
      setCurrentMoney()
    }
  })

  goods.addEventListener('click', (e) => {
    const target = e.target
    if (target.classList.contains('item')) {
      const goodsItem = target.parentElement.children
      for (let i = 0; i < goodsItem.length; i++) {
        goodsItem[i].classList.remove('active')
      }
      goodsPayMoney = target.dataset.money
      goodsId = target.dataset.id
      setCurrentMoney()
      target.classList.add('active')
    }
  })

  vips.addEventListener('click', (e) => {
    const target = e.target
    if (target.classList.contains('item')) {
      const vipsItem = target.parentElement.children
      for (let i = 0; i < vipsItem.length; i++) {
        vipsItem[i].classList.remove('active')
      }
      vipPayMoney = target.dataset.money
      vipId = target.dataset.id
      setCurrentMoney()
      target.classList.add('active')
    }
  })

  // 支付方式切换
  const payWay = document.querySelector('.item-box')
  const payItem = payWay.querySelectorAll('.type-item')
  payWay.addEventListener('click', (e) => {
    const target = e.target
    if (target.classList.contains('type-item')) {
      for (let i = 0; i < payItem.length; i++) {
        payItem[i].classList.remove('active')
      }
      target.classList.add('active')
    }
    payType = target.dataset.type
  })

  // 登录方式切换
  const loginWay = document.querySelector('.login-type')
  loginWay.addEventListener('click', (e) => {
    const target = e.target
    if (target.tagName === 'SPAN') {
      const typeItem = target.parentElement.children
      let idx
      for (let i = 0; i < typeItem.length; i++) {
        typeItem[i].classList.remove('active')
        if (typeItem[i] === target) {
          idx = i
        }
      }
      target.classList.add('active')
      if (idx === 0) {
        loginType = 'pass'
        smsInput.style.display = 'none'
        passInput.style.display = 'block'
      } else {
        loginType = 'code'
        passInput.style.display = 'none'
        smsInput.style.display = 'flex'
      }
    }
  })

  // 关闭dialog
  const close = dialog.querySelector('.close')
  close.addEventListener('click', () => {
    closeDialog()
  })
  const mask = dialog.querySelector('.mask')
  mask.addEventListener('click', () => {
    closeDialog()
  })

  // 点击确认支付
  const payBtn = document.querySelector('.pay-btn')
  payBtn.addEventListener('click', handleClickPay)

  // 点击登录
  loginBtn1.addEventListener('click', handleLogin)
  // 点击支付
  payBtn1.addEventListener('click', handlePay)
  // 获取验证码
  smsBtn.addEventListener('click', handleGetSms)
}

// 点击登录按钮（登录或退出登录）
function handleClickLogin() {
  const token = localStorage.getItem('token')
  if (!token) {
    openDialog('login')
  } else {
    handleLoginResult()
    localStorage.removeItem('token')
    localStorage.removeItem('userinfo')
    Qmsg.success('退出登录成功')
  }
}

// 点击支付
async function handleClickPay() {
  const token = localStorage.getItem('token')
  if (!token) {
    Qmsg.warning('请先登录')
    openDialog('login')
    return
  }
  const userinfo = JSON.parse(localStorage.getItem('userinfo') || '{}')
  console.log(vipId, goodsId)
  const id = buyType === 'vip' ? vipId : goodsId
  if (!id) {
    Qmsg.warning('请选择要购买的商品')
    return
  }
  const api = buyType === 'vip' ? '/vip/add_vip_order' : '/vip/add_recharge'
  const d =
    buyType === 'vip'
      ? {
          token,
          vip_id: id
        }
      : {
          token,
          good_id: id
        }
  order_sn = (await ajax(api, d)).order_sn
  const payInfo = document.querySelector('.pay-info')
  payInfo.innerHTML = `
  <div>
    <span>充值ID:</span><span>${userinfo.user_id || ''}</span>
  </div>
  <div>
    <span>用户昵称:</span><span>${userinfo.nickname || ''}</span>
  </div>
  <div>
    <span>支付方式：</span><span>${payType === 'wx' ? '微信' : '支付宝'}</span>
  </div>
  <div>
    <span>支付金额：</span><span>${
      buyType === 'vip' ? vipPayMoney : goodsPayMoney
    }元</span>
  </div>
  `
  openDialog('pay')
}

// 登录
function handleLogin() {
  const mobile = phone.value
  const password = pass.value
  const sms = code.value
  if (!mobile) {
    return Qmsg.warning('请输入手机号')
  }
  if (loginType === 'pass' && !password) {
    return Qmsg.warning('请输入密码')
  } else if (loginType === 'code' && !sms) {
    return Qmsg.warning('请输入验证码')
  }
  let api = '/index/login'
  let d = {
    account: mobile,
    password,
    pid: getUrlQuery(location.href).pid || ''
  }
  if (loginType === 'code') {
    api = '/index/mobilelogin'
    d = {
      mobile,
      captcha: sms,
      pid: getUrlQuery(location.href).pid || 'ryaYRn'
    }
  }
  ajax(api, d).then((res) => {
    const userinfo = res.userinfo
    localStorage.setItem('token', userinfo.token)
    Qmsg.success('登录成功！')
    closeDialog()
    handleLoginResult(userinfo)
  })
}

// 处理登录结果
function handleLoginResult(data) {
  if (data) {
    localStorage.setItem('userinfo', JSON.stringify(data))
    logined.querySelector('.avatar').src = data.avatar
    logined.querySelector('.nickname').innerHTML = data.nickname
    logined.querySelector('.userid').innerHTML = `ID:${data.user_id}`
    notLogin.style.display = 'none'
    logined.style.display = 'flex'
    loginBtn.innerHTML = '退出登录'
  } else {
    logined.style.display = 'none'
    notLogin.style.display = 'block'
    loginBtn.innerHTML = '立即登录'
  }
}

// 支付
function handlePay() {
  if (!order_sn) {
    Qmsg.warning('订单失效，请重新下单！')
    closeDialog()
    return
  }
  ajax('/money/pay', {
    order_sn,
    pay_type: payType === 'ali' ? (isH5 ? 'alimp' : 'aliweb') : 'wxweb'
  }).then((res) => {
    if (payType === 'ali') {
      const url = res.url
      window.location.href = url
    } else {
      // TODO: 微信支付
      if (isWx) {
      } else {
        window.location.href = res.url
      }
    }
  })
}

// 设置应付金额
function setCurrentMoney() {
  const money = buyType === 'vip' ? vipPayMoney : goodsPayMoney
  moneyBox.forEach((item) => {
    item.innerHTML = money
  })
}

// 获取验证码
function handleGetSms() {
  if (smsBtn.innerHTML !== '获取验证码') {
    return
  }
  const mobile = phone.value
  if (!mobile) {
    return Qmsg.warning('请输入手机号')
  }
  smsBtn.innerHTML = '发送中...'
  ajax('/sms/send', {
    mobile,
    event: 'mobilelogin'
  }).then((res) => {
    const time = 60
    smsBtn.innerHTML = time
    startCountDown(time)
  })
}

// 倒计时
function startCountDown(time) {
  const timer = setInterval(() => {
    time--
    if (time > 0) {
      smsBtn.innerHTML = time
    } else {
      smsBtn.innerHTML = '获取验证码'
      clearInterval(timer)
    }
  }, 1000)
}

// 获取vip商品列表
function getVipList() {
  let html = ''
  ajax(
    '/vip/good_list',
    {
      sys_type: 1
    },
    'POST',
    false
  ).then((res) => {
    res.forEach((item, index) => {
      html += `
        <div class="item${index ? '' : ' active'}" data-money="${
        item.now_price
      }" data-id="${item.vip_id}">
          <div>
            ${item.name.replace('会员', '')}
            <img src="./images/vip.png" alt="" />
          </div>
          <span>${item.now_price}元</span>
        </div>
      `
    })
    if (res.length) {
      vipPayMoney = res[0].now_price
      vipId = res[0].vip_id
    }
    setCurrentMoney()
    vips.innerHTML = html
  })
}

// 获取钻石商品列表
function getGoodsList() {
  let html = ''
  ajax(
    '/vip/recharge_good_list',
    {
      sys_type: 1
    },
    'POST',
    false
  ).then((res) => {
    res.forEach((item, index) => {
      html += `
        <div class="item${index ? '' : ' active'}" data-money="${
        item.price
      }" data-id="${item.good_id}">
          <div>
            ${item.diamond}钻石
            <img src="./images/zs.png" alt="" />
          </div>
          <span>${item.price}元</span>
        </div>
      `
    })
    if (res.length) {
      goodsPayMoney = res[0].price
      goodsId = res[0].good_id
    }
    goods.innerHTML = html
  })
}

// 打开dialog
function openDialog(type) {
  if (type === 'login') {
    loginBox.style.display = 'block'
    payBox.style.display = 'none'
  } else {
    loginBox.style.display = 'none'
    payBox.style.display = 'block'
  }
  dialog.style.display = 'flex'
  requestAnimationFrame(() => {
    dialog.classList.add('mk-show')
  })
}

// 关闭dialog
function closeDialog() {
  dialog.classList.remove('mk-show')
  setTimeout(() => {
    dialog.style.display = 'none'
  }, 300)
}

// 消息提醒
function showMessage(text) {
  if (message) {
    document.body.removeChild(message)
    clearTimeout(timer)
    clearTimeout(timer1)
  }

  message = document.createElement('div')
  message.classList.add('toast')
  message.innerHTML = text
  document.body.appendChild(message)
  requestAnimationFrame(() => {
    message.classList.add('show')
  })
  timer = setTimeout(() => {
    message.classList.remove('show')
    timer1 = setTimeout(() => {
      document.body.removeChild(message)
      message = null
    }, 300)
  }, 1500)
}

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
      } else if (code === '10001') {
        Qmsg.error('登录失效，请重新登录！')
        handleLoginResult()
        localStorage.removeItem('token')
        localStorage.removeItem('userinfo')
        return Promise.reject(res)
      } else {
        Qmsg.error(msg || '操作失败，请稍后重试！')
        return Promise.reject(res)
      }
    })
}

function getUrlQuery(url = '') {
  const idx = url.indexOf('?')
  if (idx > -1) {
    const search = url.slice(idx + 1)
    const searchArray = search.split('&')
    return searchArray
      .map((item) => {
        const [key, rawValue = ''] = item.split('=')
        let value = decodeURIComponent(rawValue)
        if (/^\d*(\.?\d+)?$/.test(value)) {
          value = Number(value)
        } else if (value === 'true' || value === 'false') {
          value = value === 'true' ? true : false
        }
        return { [key]: value }
      })
      .reduce(
        (r, p) => ({
          ...r,
          ...p
        }),
        {}
      )
  }
  return {}
}
