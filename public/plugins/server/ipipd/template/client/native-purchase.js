(function () {
  'use strict';
  // The active IPD cart template supplies the markup. Only use components
  // exposed by the IDCsmart checkout shell.
  var panel = document.getElementById('ipipd-native-panel');
  if (!panel || typeof Vue === 'undefined' || typeof customGoods === 'undefined' ||
      typeof discountCode === 'undefined' || typeof eventCode === 'undefined' ||
      !window.lang || typeof formatNuberFiexd !== 'function') return;

  function result(response) {
    if (!response || !response.data || response.data.status !== 200) throw response;
    return response.data.data;
  }
  function message(error, fallback) {
    return (error && error.data && error.data.msg) || fallback;
  }
  panel.mountPurchase = function (root, data, selection, status, stock) {
    var common = JSON.parse(localStorage.getItem('common_set_before') || '{}');
    var addons = JSON.parse(document.getElementById('addons_js').getAttribute('addons_js') || '[]');
    var plugins = addons.map(function (item) { return item.name; });
    var editing = new URLSearchParams(location.search).get('change') === 'true';
    var generation = 0, timer, confirmed = '', blocked = '', position, original;
    function cartIdentity(item) {
      var c = item.config_options || {};
      return JSON.stringify([Number(item.qty), c.ipipd_variant_key || '', String(c.ipipd_isp_type),
        c.ipipd_line_tag || '', c.ipipd_cidr || '']);
    }
    var options = {
      components: {customGoods:customGoods, discountCode:discountCode, eventCode:eventCode},
      filters: {
        filterMoney: function (v) { return formatNuberFiexd(v); }
      },
      data: function () {
        return {
          lang:window.lang, id:Number(root.dataset.productId), commonData:common, editing:editing,
          orderData:{qty:1,duration:0}, cycle:data.cycle || '', details:[],
          dataLoading:true, submitLoading:false, cartDialog:false, ready:false,
          unitPrice:0, totalPrice:0, originalPrice:0,
          customfield:{promo_code:'', event_promotion:''},
          self_defined_field:{}, is_show_custom:false, promoBusy:false, restoredPromo:false,
          isShowPromo:plugins.includes('PromoCode'), isUseDiscountCode:false,
          isShowFull:plugins.includes('EventPromotion')
        };
      },
      computed: {
        cannotSubmit: function () { return !this.ready || this.dataLoading || this.promoBusy || this.submitLoading; }
      },
      watch: {'orderData.qty': function () { this.refresh(); }},
      methods: {
        restoreCart: function (restore) {
          if (!editing) return;
          try {
            var entry = JSON.parse(sessionStorage.getItem('product_information'));
            if (!entry || !Number.isInteger(entry.position) || entry.position < 0 ||
                !entry.config_options || !restore(entry.config_options)) throw Error();
            position = entry.position;
            original = cartIdentity(entry);
            this.orderData.qty = Number(entry.qty);
            this.self_defined_field = entry.self_defined_field || {};
            this.customfield = Object.assign({}, this.customfield, entry.customfield);
            this.restoredPromo = this.isUseDiscountCode = !!this.customfield.promo_code;
          } catch (_) { blocked = '原购物车配置已变化，请返回购物车重新选择。'; }
        },
        getDiscount: function (args) {
          this.customfield.promo_code = args[1];
          this.isUseDiscountCode = true;
          this.refresh();
        },
        removeDiscountCode: function () {
          this.customfield.promo_code = '';
          this.restoredPromo = this.isUseDiscountCode = false;
          this.refresh();
        },
        eventChange: function (event) {
          var id = event.id || '';
          if (id === this.customfield.event_promotion) return;
          this.customfield.event_promotion = id;
          this.refresh();
        },
        payload: function () {
          var request = selection();
          request.qty = this.orderData.qty;
          request.customfield = Object.assign({}, this.customfield);
          return request;
        },
        refresh: function () {
          var current = ++generation, qty = this.orderData.qty, count = stock();
          clearTimeout(timer);
          confirmed = '';
          this.ready = this.dataLoading = false;
          this.totalPrice = this.originalPrice = 0;
          this.details = [
            ['地区','region'], ['IP 类型','isp-type'], ['线路','line'], ['网段','cidr']
          ].map(function (field) {
            var group = document.getElementById('ipipd-order-' + field[1]);
            var chosen = field[1] === 'region' ? group : group.querySelector('.is-selected .ipipd-choice-name');
            return {name:field[0], value:chosen ? chosen.textContent : '请选择'};
          });
          var problem = blocked;
          if (!problem && (count === null || !Number.isFinite(count))) problem = '请重新选择可用线路和网段。';
          if (!problem && (!Number.isInteger(qty) || qty < 1)) problem = '请输入正整数数量。';
          if (!problem && qty > count) problem = '库存不足，当前配置仅剩 ' + count + ' 个';
          status.textContent = problem;
          if (problem) return;
          var request = this.payload();
          this.dataLoading = true;
          timer = setTimeout(() => this.quote(current, request), 200);
        },
        quote: async function (current, request) {
          try {
            var params = {qty:request.qty, config_options:Object.assign({}, request.config_options, {
              promo_code:request.customfield.promo_code, event_promotion:request.customfield.event_promotion
            })};
            var q = result(await window.Axios.post('/product/' + this.id + '/config_option', params));
            if (current !== generation) return;
            var price = Number(q.price), total = Number(q.price_total);
            if (!Number.isFinite(price) || price <= 0 || !Number.isFinite(total) || total < 0 ||
                q.price_total == null || !(Number(q.duration) > 0)) throw Error();
            if (request.customfield.promo_code && !(Number(q.price_promo_code_discount) > 0)) {
              status.textContent = '优惠码未生效，请移除后重新选择。';
              return;
            }
            this.originalPrice = price;
            this.totalPrice = total;
            this.unitPrice = (price / request.qty).toFixed(2);
            this.orderData.duration = Number(q.duration);
            this.cycle = q.billing_cycle || (q.duration / 86400 + ' 天');
            confirmed = JSON.stringify(request);
            this.ready = true;
          } catch (error) {
            if (current === generation) status.textContent = message(error, '报价失败，请重新选择。');
          } finally { if (current === generation) this.dataLoading = false; }
        },
        goToCart: function () { location.href = '/cart/shoppingCar.htm'; },
        addCart: function () { return this.submit('add'); },
        changeCart: function () { return this.submit('edit'); },
        buyNow: function () { return this.submit('buy'); },
        submit: async function (action) {
          if (blocked || !this.ready || this.dataLoading || this.promoBusy || this.submitLoading) return;
          var request = this.payload(), submittedQuote = confirmed;
          if (confirmed !== JSON.stringify(request)) return this.refresh();
          if (action === 'buy' && common.custom_fields && common.custom_fields.before_settle === 1) {
            window.open('/account.htm'); return;
          }
          if (!this.$refs.fields.getSelfDefinedField()) return;
          request.self_defined_field = this.self_defined_field;
          this.submitLoading = true;
          try {
            if (action === 'buy') {
              sessionStorage.setItem('product_information', JSON.stringify(request));
              location.href = '/cart/settlement.htm?id=' + this.id;
              return;
            }
            if (action === 'edit') {
              var item = result(await window.Axios.get('/cart')).list[position];
              if (!item || Number(item.product_id) !== this.id || cartIdentity(item) !== original) {
                blocked = '购物车已变化，请返回购物车重新编辑。';
                this.submitLoading = false;
                this.refresh();
                return;
              }
              if (confirmed !== submittedQuote) {
                this.submitLoading = false;
                return;
              }
              request.position = position;
              result(await window.Axios.put('/cart/' + position, request));
              sessionStorage.removeItem('product_information');
              this.goToCart();
              return;
            }
            result(await window.Axios.post('/cart', request));
            this.cartDialog = true;
            this.submitLoading = false;
            window.Axios.get('/cart').then(function (r) {
              localStorage.setItem('cartNum', 'cartNum-' + result(r).list.length);
            }).catch(function () {});
          } catch (error) {
            this.submitLoading = this.ready = false;
            if (!error || !error.data || !error.data.status) blocked = '提交结果未确认，请先到购物车核对，避免重复提交。';
            status.textContent = blocked || message(error, '提交失败，请重新选择。');
          }
        }
      }
    };
    // Themes can enhance the standard cart DOM before Vue compiles it.
    // Keep the working order form outside Vue until the new panel is ready.
    var holder = document.createElement('template');
    holder.innerHTML = panel.textContent.trim();
    var target = holder.content.firstElementChild;
    root.parentNode.insertBefore(target, root);
    var vm;
    try {
      vm = new Vue(options).$mount(target);
    } finally {
      target.remove();
    }
    var layout = vm.$el;
    if (!vm.$refs.bar || !vm.$refs.fields || !vm.$refs.options) {
      vm.$destroy();
      if (layout) layout.remove();
      return null;
    }
    vm.$refs.options.appendChild(root);
    root.querySelector('.ipipd-order-purchase').remove();
    var main = root.closest('main.el-main') || layout;
    function fit() {
      if (getComputedStyle(vm.$refs.bar).position !== 'fixed') {
        layout.style.removeProperty('--ipd-left');
        layout.style.removeProperty('--ipd-right');
        layout.style.removeProperty('padding-bottom');
        return;
      }
      var bounds = main.getBoundingClientRect();
      layout.style.setProperty('--ipd-left', Math.max(0, bounds.left) + 'px');
      layout.style.setProperty('--ipd-right', Math.max(0, document.documentElement.clientWidth - bounds.right) + 'px');
      layout.style.paddingBottom = (vm.$refs.bar.offsetHeight + 16) + 'px';
    }
    fit();
    if (window.ResizeObserver) {
      var observer = new ResizeObserver(fit);
      observer.observe(main);
      observer.observe(vm.$refs.bar);
      vm.$once('hook:beforeDestroy', function () { observer.disconnect(); });
    }
    window.addEventListener('resize', fit);
    vm.$once('hook:beforeDestroy', function () { window.removeEventListener('resize', fit); });
    return vm;
  };
}());
