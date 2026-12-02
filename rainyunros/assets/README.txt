assets/s3.js 由以下 npm 包打包生成（esbuild，IIFE，minify）：

- @aws-sdk/client-s3
- @aws-sdk/s3-request-presigner
- spark-md5（用于 DeleteObjects 的 Content-MD5）

AWS SDK v3 使用 Apache-2.0 许可证：https://github.com/aws/aws-sdk-js-v3
spark-md5 使用 MIT 许可证：https://github.com/satazor/js-spark-md5

重新构建入口见开发目录 s3-entry.js；生产环境不需要 Node.js。
