const webpackConfig = require('@nextcloud/webpack-vue-config')
const path = require('path')

// entry 'main' → js/farmacia-main.js (matches Util::addScript in PageController).
webpackConfig.entry = { main: path.join(__dirname, 'src', 'main.js') }

// css-loader follows devtool, and the base config's production 'source-map' made it
// inline each style block's whole source, the component's .vue file included, in the
// bundle (#116). The development build's 'cheap-source-map' never turned them on.
for (const rule of webpackConfig.module.rules) {
	if (rule.use) {
		rule.use = rule.use.map((loader) => (loader === 'css-loader' ? { loader, options: { sourceMap: false } } : loader))
	}
}

module.exports = webpackConfig
