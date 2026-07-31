#!/usr/bin/env node

const { imaApi } = require('/workspace/ima-skills/ima-skill/ima_api.cjs');

const opts = {
  clientId: "71b6057f5c165929870d87f6f38d65e6",
  apiKey: "tLzCZcbBK83o5B9O6y43eWukSseEzJ2HKHwnc2J6uCPS0y7RY4D7HIYcwVRfy00AhydVfe/hsw=="
};

const KB_ID = "inBZr2t6PDqc-HPSI8l9bCS5A9062J4zZ65o-R3gZTE=";

async function main() {
  console.log("=== 搜索对应录音的笔记/转写内容 ===\n");
  
  // 获取录音列表
  console.log("1. 获取知识库录音列表:");
  let resp = await imaApi("openapi/wiki/v1/get_knowledge_list", {
    knowledge_base_id: KB_ID,
    folder_id: "folder_7488842156235692",
    cursor: "",
    limit: 50
  }, opts);
  const recordings = JSON.parse(resp).data.knowledge_list.filter(x => x.media_type === 15);
  console.log("   找到录音数量:", recordings.length, "\n");
  
  // 逐个用标题搜索笔记
  console.log("2. 用录音标题搜索笔记（找对应的转写笔记）:");
  for (const rec of recordings.slice(0, 5)) {
    try {
      const title = rec.title.substring(0, 20);
      const result = await imaApi("openapi/note/v1/search_note", {
        search_type: 0,
        query_info: { title: title },
        start: 0,
        end: 10
      }, opts);
      const parsed = JSON.parse(result);
      const hits = (parsed.data.search_note_infos || []).length;
      if (hits > 0) {
        console.log(`   ✅ "${title}" 找到 ${hits} 条匹配笔记`);
        for (const info of parsed.data.search_note_infos) {
          const note = info.note_book_info;
          console.log(`      - note_id=${note.note_id}, title=${note.title}`);
        }
      }
    } catch(e) {}
  }
  
  // 搜索所有笔记，看有没有转写相关的
  console.log("\n3. 列出最近的笔记:");
  try {
    const result = await imaApi("openapi/note/v1/list_note", {
      folder_id: "", sort_type: 0, cursor: "", limit: 30
    }, opts);
    const notes = JSON.parse(result).data.note_book_list || [];
    console.log(`   共找到 ${notes.length} 篇笔记:`);
    for (const n of notes) {
      console.log(`   - ${n.title} [note_id=${n.note_id}]`);
    }
  } catch(e) {}
}

main().catch(console.error);