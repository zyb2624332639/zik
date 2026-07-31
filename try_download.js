#!/usr/bin/env node
// 尝试下载录音并转写
const { imaApi } = require('/workspace/ima-skills/ima-skill/ima_api.cjs');
const https = require('https');
const http = require('http');
const fs = require('fs');

const opts = {
  clientId: "71b6057f5c165929870d87f6f38d65e6",
  apiKey: "tLzCZcbBK83o5B9O6y43eWukSseEzJ2HKHwnc2J6uCPS0y7RY4D7HIYcwVRfy00AhydVfe/hsw=="
};

const KB_ID = "inBZr2t6PDqc-HPSI8l9bCS5A9062J4zZ65o-R3gZTE=";

function downloadFile(url, headers, dest) {
  return new Promise((resolve, reject) => {
    const lib = url.startsWith('https') ? https : http;
    const req = lib.get(url, { headers }, (res) => {
      if (res.statusCode >= 300 && res.statusCode < 400 && res.headers.location) {
        return downloadFile(res.headers.location, headers, dest).then(resolve).catch(reject);
      }
      if (res.statusCode !== 200) {
        reject(new Error(`HTTP ${res.statusCode}`));
        return;
      }
      const file = fs.createWriteStream(dest);
      res.pipe(file);
      file.on('finish', () => { file.close(); resolve(dest); });
      file.on('error', reject);
    });
    req.on('error', reject);
    req.setTimeout(60000, () => { req.destroy(); reject(new Error('timeout')); });
  });
}

async function main() {
  // 1. 先尝试各种方式获取录音 URL
  console.log("=== 尝试获取录音下载 URL ===\n");
  
  const mediaId = "soundrecording_6143ed5f57adcdf38263c99d4d746be2_1a7dd7ea3249f64a332b3041959f91d17484609986060831";
  
  const tests = [
    ["get_media_info with type=0", { media_id: mediaId }],
    ["get_media_info with type=1", { media_id: mediaId, type: 1 }],
    ["get_media_info with type=2", { media_id: mediaId, type: 2 }],
    ["get_media_info v2", { media_id: mediaId, version: 2 }],
    ["get_media_info notebook", { media_id: mediaId, resource_type: "note" }],
  ];
  
  for (const [name, body] of tests) {
    try {
      const resp = await imaApi("openapi/wiki/v1/get_media_info", body, opts);
      const p = JSON.parse(resp);
      if (p.code === 0 && p.data && p.data.url_info) {
        console.log(`✅ ${name}: code=0, URL = ${p.data.url_info.url.substring(0, 80)}...`);
        console.log("   Full headers:", JSON.stringify(p.data.url_info.headers));
        
        // Try to download
        const dest = `/workspace/test_recording.mp3`;
        try {
          await downloadFile(p.data.url_info.url, p.data.url_info.headers || {}, dest);
          const stats = fs.statSync(dest);
          console.log(`   ✅ 下载成功! 大小: ${(stats.size/1024).toFixed(1)} KB`);
        } catch(err) {
          console.log(`   ❌ 下载失败: ${err.message}`);
        }
        return;
      } else {
        console.log(`   ${name}: code=${p.code} msg=${p.msg}`);
      }
    } catch(e) {
      console.log(`   ${name}: err ${e.message}`);
    }
  }
  
  console.log("\n=== 尝试使用 notes 模块（看 notebook_ext_info 是否有 note_id）===\n");
  // 遍历搜索结果，看是否有录音的 notebook_ext_info 里有 note_id
  let resp = await imaApi("openapi/wiki/v1/get_knowledge_list", {
    knowledge_base_id: KB_ID,
    folder_id: "folder_7488842156235692",
    cursor: "",
    limit: 5
  }, opts);
  const list = JSON.parse(resp).data.knowledge_list;
  for (const item of list) {
    console.log(`  media: ${item.title.substring(0, 20)}... (type=${item.media_type}, id=${item.media_id.substring(0, 40)}...)`);
  }
}

main().catch(console.error);