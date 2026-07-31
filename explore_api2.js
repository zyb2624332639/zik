#!/usr/bin/env node

const { imaApi } = require('/workspace/ima-skills/ima-skill/ima_api.cjs');

const mediaId = "soundrecording_6143ed5f57adcdf38263c99d4d746be2_1a7dd7ea3249f64a332b3041959f91d17484609986060831";

const opts = {
  clientId: "71b6057f5c165929870d87f6f38d65e6",
  apiKey: "tLzCZcbBK83o5B9O6y43eWukSseEzJ2HKHwnc2J6uCPS0y7RY4D7HIYcwVRfy00AhydVfe/hsw=="
};

// 更全面的 API 探索
const testAPIs = [
  // Transcript / 原文
  ["openapi/wiki/v1/get_transcript", { media_id: mediaId }],
  ["openapi/wiki/v1/get_media_transcript", { media_id: mediaId }],
  ["openapi/wiki/v1/get_recording_transcript", { media_id: mediaId }],
  ["openapi/wiki/v1/get_audio_transcript", { media_id: mediaId }],
  ["openapi/recording/v1/get_transcript", { media_id: mediaId }],
  ["openapi/recording/v1/get_text", { recording_id: mediaId }],
  ["openapi/recording/v1/get_original", { recording_id: mediaId }],
  ["openapi/media/v1/recording_transcript", { media_id: mediaId }],
  ["openapi/speech/v1/get_transcript", { media_id: mediaId }],
  
  // Summary / 速览 / 纪要
  ["openapi/wiki/v1/get_media_summary", { media_id: mediaId }],
  ["openapi/wiki/v1/get_summary", { media_id: mediaId }],
  ["openapi/wiki/v1/get_outline", { media_id: mediaId }],
  ["openapi/wiki/v1/get_media_outline", { media_id: mediaId }],
  ["openapi/wiki/v1/get_minutes", { media_id: mediaId }],
  ["openapi/wiki/v1/get_media_minutes", { media_id: mediaId }],
  
  // Different content types
  ["openapi/wiki/v1/get_media_info", { media_id: mediaId, format: "transcript" }],
  ["openapi/wiki/v1/get_media_info", { media_id: mediaId, return_text: true }],
  ["openapi/wiki/v1/get_media_info", { media_id: mediaId, content_type: 2 }],
  ["openapi/wiki/v1/get_media_info", { media_id: mediaId, with_transcript: 1 }],
  ["openapi/wiki/v1/get_media_info", { media_id: mediaId, scene: 1 }],
  
  // Note content
  ["openapi/note/v1/get_doc_content", { note_id: mediaId, target_content_format: 0 }],
  
  // Full content
  ["openapi/wiki/v1/get_media_content", { media_id: mediaId }],
  ["openapi/wiki/v1/get_full_content", { media_id: mediaId }],
  ["openapi/wiki/v1/get_all_info", { media_id: mediaId }],
  
  // Knowledge search with content
  ["openapi/wiki/v1/search_knowledge", { query: "没有签到的去后边签到哈", knowledge_base_id: "inBZr2t6PDqc-HPSI8l9bCS5A9062J4zZ65o-R3gZTE=", cursor: "" }],
];

async function main() {
  console.log("=== IMA API 深度探索 ===\n");
  
  for (const [apiPath, body] of testAPIs) {
    try {
      const result = await imaApi(apiPath, body, opts);
      const parsed = JSON.parse(result);
      
      // Only show interesting results
      if (parsed.code === 0) {
        const dataStr = JSON.stringify(parsed.data).substring(0, 500);
        if (dataStr.length > 20 && !dataStr.includes("\"notebook_ext_info\":null") || dataStr.includes("transcript") || dataStr.includes("text") || dataStr.includes("content")) {
          console.log(`✅ [${parsed.code}] ${apiPath}`);
          console.log("  Body:", JSON.stringify(body));
          console.log("  Data:", dataStr);
          console.log();
        }
      } else if (parsed.code !== 110012 && parsed.code !== 110001 && parsed.code !== 220030) {
        console.log(`⚠️  [${parsed.code}] ${apiPath} - ${parsed.msg}`);
      }
    } catch (e) {
      // silent
    }
  }
  
  console.log("\n=== 搜索笔记中是否有转写内容 ===");
  try {
    const result = await imaApi("openapi/note/v1/search_note", {
      search_type: 1,
      query_info: { content: "没有签到的去后边签到" },
      start: 0,
      end: 20
    }, opts);
    const parsed = JSON.parse(result);
    console.log("搜索笔记结果 (code:", parsed.code, "):");
    console.log(JSON.stringify(parsed.data, null, 2).substring(0, 800));
  } catch (e) {}
}

main().catch(console.error);