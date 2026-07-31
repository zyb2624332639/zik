#!/usr/bin/env node

const fs = require('fs');
const path = require('path');
const { imaApi } = require('/workspace/ima-skills/ima-skill/ima_api.cjs');

const mediaId = "soundrecording_6143ed5f57adcdf38263c99d4d746be2_bcee312c99155a7283182a7dbdb799977484609986060831";

const apiPaths = [
  "openapi/wiki/v1/get_media_info",
  "openapi/wiki/v1/get_media_transcript",
  "openapi/wiki/v1/get_transcript",
  "openapi/wiki/v1/get_original_text",
  "openapi/wiki/v1/get_media_text",
  "openapi/wiki/v1/get_media_content",
  "openapi/wiki/v1/get_media_smmary",
  "openapi/wiki/v1/get_summary",
  "openapi/wiki/v1/get_media_outline",
  "openapi/wiki/v1/get_media_details",
  "openapi/wiki/v1/get_media_analysis",
  "openapi/media/v1/get_transcript",
  "openapi/media/v1/get_text",
  "openapi/media/v1/get_content",
  "openapi/note/v1/get_media_content",
  "openapi/note/v1/get_doc_content",
  "openapi/audio/v1/get_transcript",
  "openapi/audio/v1/get_text",
  "openapi/v1/wiki/get_media_info",
];

const bodies = [
  { media_id: mediaId },
  { media_id: mediaId, type: 0 },
  { media_id: mediaId, type: 1 },
  { media_id: mediaId, type: 2 },
  { media_id: mediaId, format: "txt" },
  { media_id: mediaId, format: "json" },
  { media_id: mediaId, content_type: 0 },
  { media_id: mediaId, content_type: 1 },
  { media_id: mediaId, get_transcript: true },
  { media_id: mediaId, get_summary: true },
  { media_id: mediaId, get_all: true },
];

async function main() {
  console.log("=== 开始探索 IMA API 获取转写文本 ===\n");
  console.log("目标 media_id:", mediaId, "\n");

  for (const apiPath of apiPaths) {
    for (const body of bodies.slice(0, 3)) {
      try {
        const result = await imaApi(apiPath, body, {
          clientId: "71b6057f5c165929870d87f6f38d65e6",
          apiKey: "tLzCZcbBK83o5B9O6y43eWukSseEzJ2HKHwnc2J6uCPS0y7RY4D7HIYcwVRfy00AhydVfe/hsw=="
        });
        
        const parsed = JSON.parse(result);
        // Skip errors that look like invalid API
        if (parsed.code !== 220030 && parsed.code !== 110012 && parsed.code !== 110001) {
          console.log(`✅ 发现接口: ${apiPath}`);
          console.log("  请求体:", JSON.stringify(body));
          console.log("  响应:", JSON.stringify(parsed, null, 2).substring(0, 1000));
          console.log();
        }
      } catch (e) {
        // skip errors
      }
    }
  }

  console.log("\n=== 探索完成 ===");
}

main().catch(console.error);