const path = require('path')
const { VueLoaderPlugin } = require('vue-loader')

module.exports = {
	entry: {
		admin: './src/admin.js',
		dashboard: './src/dashboard.js',
		'folder-protection-ui': './src/folder-protection-ui.js',
	},
	output: {
		path: path.resolve(__dirname, 'js'),
		filename: '[name].js',
		// Lazy chunks of @nextcloud/vue (e.g. NcRichText): same naming as Nextcloud's own
		// apps, with a content hash so a browser never pairs a new bundle with an old chunk.
		chunkFilename: 'folder_protection-[name].js?v=[contenthash]',
	},
	devtool: 'source-map', // ← IMPORTANTE: usar source-map em vez de eval
	module: {
		rules: [
			{
				test: /\.vue$/,
				loader: 'vue-loader',
			},
			{
				test: /\.css$/,
				use: ['vue-style-loader', 'css-loader'],
			},
			{
				test: /\.js$/,
				exclude: /node_modules/,
				use: {
					loader: 'babel-loader',
					options: {
						presets: ['@babel/preset-env'],
					},
				},
			},
		],
	},
	plugins: [
		new VueLoaderPlugin(),
	],
	resolve: {
		alias: {
			vue$: 'vue/dist/vue.esm.js',
		},
		extensions: ['*', '.js', '.vue', '.json'],
	},
	mode: 'development', // ou 'production'
	performance: {
		hints: false, // Remove os warnings de performance
	},
}
