import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  formatIpLocation,
  getIpLocationVersion,
  preloadIpLocationConverter,
  subscribeIpLocationReady,
} from '../src/lib/ipLocation.ts';

test('Taiwan labels normalize synchronously before OpenCC finishes lazy-loading', async () => {
  const beforeVersion = getIpLocationVersion();
  let notified = 0;
  const unsubscribe = subscribeIpLocationReady(() => {
    notified += 1;
  });

  // Synchronous fallback before lazy OpenCC chunk resolves must never flash 中国台湾省
  assert.equal(formatIpLocation('中国台湾省', 'zh-TW'), '台灣');
  assert.equal(formatIpLocation('中国台湾省台北【台湾固网】', 'zh-TW'), '台灣台北【台湾固网】');

  await preloadIpLocationConverter('zh-TW');
  await preloadIpLocationConverter('zh-HK');
  unsubscribe();

  assert.ok(getIpLocationVersion() >= beforeVersion + 2);
  assert.ok(notified >= 2);
});

test('zh-TW converts Chinese provinces, cities, countries and ISPs without mixed scripts', async () => {
  await preloadIpLocationConverter('zh-TW');

  assert.equal(formatIpLocation('中国河南省郑州市【联通】', 'zh-TW'), '中國河南省鄭州市【聯通】');
  assert.equal(formatIpLocation('澳大利亚', 'zh-TW'), '澳洲');
  assert.equal(formatIpLocation('美国加利福尼亚洛杉矶【Cloudflare】', 'zh-TW'), '美國加州洛杉磯【Cloudflare】');
  assert.equal(formatIpLocation('新加坡【阿里云】', 'zh-TW'), '新加坡【阿里雲】');
  assert.equal(formatIpLocation('中国广东省深圳市【腾讯云】', 'zh-TW'), '中國廣東省深圳市【騰訊雲】');
  assert.equal(formatIpLocation('日本东京【NTT】', 'zh-TW'), '日本東京【NTT】');
  assert.equal(formatIpLocation('辽宁省沈阳市【电信】', 'zh-TW'), '遼寧省瀋陽市【電信】');
  assert.equal(formatIpLocation('黑龙江省哈尔滨市【移动】', 'zh-TW'), '黑龍江省哈爾濱市【移動】');
  assert.equal(formatIpLocation('台湾台北【中华电信】', 'zh-TW'), '台灣台北【中華電信】');
  assert.equal(formatIpLocation('内网IP', 'zh-TW'), '內網 IP');
  assert.equal(formatIpLocation('北京【长城宽带】', 'zh-TW'), '北京【長城寬頻】');
  assert.equal(formatIpLocation('美国【亚马逊】', 'zh-TW'), '美國【亞馬遜】');
  assert.equal(formatIpLocation('美国【微软】', 'zh-TW'), '美國【微軟】');
});

test('zh-TW and zh-HK convert rare/out-of-table geography terms via OpenCC', async () => {
  await preloadIpLocationConverter('zh-TW');
  await preloadIpLocationConverter('zh-HK');

  const cases = [
    ['中国山东省济南市历下区', '中國山東省濟南市歷下區'],
    ['中国山东省潍坊市', '中國山東省濰坊市'],
    ['中国安徽省芜湖市', '中國安徽省蕪湖市'],
    ['中国江西省赣州市', '中國江西省贛州市'],
    ['中国河北省邯郸市', '中國河北省邯鄲市'],
    ['内蒙古呼伦贝尔市', '內蒙古呼倫貝爾市'],
    ['新疆乌鲁木齐市', '新疆烏魯木齊市'],
    ['贵州省黔东南苗族侗族自治州', '貴州省黔東南苗族侗族自治州'],
    ['甘肃省酒泉市', '甘肅省酒泉市'],
    ['斯洛伐克布拉迪斯拉发', '斯洛伐克布拉迪斯拉發'],
    ['越南岘港', '越南峴港'],
    ['马来西亚槟城', '馬來西亞檳城'],
    ['日本冲绳', '日本沖繩'],
    ['希腊', '希臘'],
  ];

  for (const [input, expected] of cases) {
    assert.equal(formatIpLocation(input, 'zh-TW'), expected);
    assert.equal(formatIpLocation(input, 'zh-HK'), expected);
  }
});

test('zh-TW applies Taiwanese customary names and zh-HK uses OpenCC HK preset', async () => {
  await preloadIpLocationConverter('zh-TW');
  await preloadIpLocationConverter('zh-HK');

  const twCases = [
    ['澳大利亚', '澳洲'],
    ['澳大利亚悉尼', '澳洲雪梨'],
    ['澳大利亚墨尔本', '澳洲墨爾本'],
    ['新西兰', '紐西蘭'],
    ['意大利', '義大利'],
    ['沙特阿拉伯', '沙烏地阿拉伯'],
    ['阿联酋', '阿聯'],
    ['老挝', '寮國'],
    ['朝鲜', '北韓'],
    ['巴布亚新几内亚', '巴布亞紐幾內亞'],
    ['格鲁吉亚', '喬治亞'],
    ['亚美尼亚', '亞美尼亞'],
    ['斯洛文尼亚', '斯洛維尼亞'],
    ['克罗地亚', '克羅埃西亞'],
    ['塞尔维亚', '塞爾維亞'],
    ['保加利亚', '保加利亞'],
    ['哥斯达黎加', '哥斯大黎加'],
    ['美国加利福尼亚圣何塞【Cloudflare】', '美國加州聖荷西【Cloudflare】'],
    ['美国硅谷', '美國矽谷'],
    ['美国旧金山', '美國舊金山'],
    ['美国西雅图', '美國西雅圖'],
    ['美国达拉斯', '美國達拉斯'],
    ['美国亚特兰大', '美國亞特蘭大'],
    ['美国迈阿密', '美國邁阿密'],
    ['德国法兰克福', '德國法蘭克福'],
    ['荷兰阿姆斯特丹', '荷蘭阿姆斯特丹'],
    ['韩国首尔', '韓國首爾'],
    ['美国弗吉尼亚', '美國維吉尼亞'],
    ['美国俄勒冈', '美國奧勒岡'],
    ['美国得克萨斯', '美國德州'],
    ['美国德克萨斯', '美國德州'],
    ['美国新泽西', '美國紐澤西'],
    ['美国佛罗里达', '美國佛羅里達'],
  ];

  for (const [input, expected] of twCases) {
    assert.equal(formatIpLocation(input, 'zh-TW'), expected);
  }

  // zh-HK uses OpenCC `cn -> hk` conventions without forcing TW-only overrides
  const hkCases = [
    ['新西兰', '新西蘭'],
    ['意大利', '意大利'],
    ['老挝', '老撾'],
    ['克罗地亚', '克羅地亞'],
    ['硅谷', '硅谷'],
    ['澳大利亚悉尼', '澳大利亞悉尼'],
    ['内网IP', '內網 IP'],
  ];

  for (const [input, expected] of hkCases) {
    assert.equal(formatIpLocation(input, 'zh-HK'), expected);
  }
});

test('zh-CN, zh-TW and zh-HK normalize 中国台湾 / 中国台湾省 / 台湾省 consistently', async () => {
  await preloadIpLocationConverter('zh-TW');
  await preloadIpLocationConverter('zh-HK');

  const cases = [
    ['中国台湾省', '台湾', '台灣'],
    ['中国台湾', '台湾', '台灣'],
    ['台湾省', '台湾', '台灣'],
    ['中國台灣省', '台湾', '台灣'],
    ['中國台灣', '台湾', '台灣'],
    ['台灣省', '台湾', '台灣'],
    ['中國臺灣省', '台湾', '台灣'],
    ['中國臺灣', '台湾', '台灣'],
    ['臺灣省', '台湾', '台灣'],
    ['中国 台湾省', '台湾', '台灣'],
    ['中国台湾省台北【台湾固网】', '台湾台北【台湾固网】', '台灣台北【台灣固網】'],
    ['中国台湾省 【中华电信】', '台湾 【中华电信】', '台灣 【中華電信】'],
    ['台湾省台北市【中华电信】', '台湾台北市【中华电信】', '台灣台北市【中華電信】'],
  ];

  for (const [input, expectedCn, expectedTw] of cases) {
    assert.equal(formatIpLocation(input, 'zh-CN'), expectedCn);
    assert.equal(formatIpLocation(input, 'zh'), expectedCn);
    assert.equal(formatIpLocation(input, 'zh-TW'), expectedTw);
    assert.equal(formatIpLocation(input, 'zh-HK'), expectedTw);
  }
});

test('zh-CN, en-US and ru-RU pass through backend-localized strings directly', () => {
  assert.equal(formatIpLocation('中国河南省郑州市【联通】', 'zh-CN'), '中国河南省郑州市【联通】');
  assert.equal(formatIpLocation('中国河南省郑州市【联通】', 'zh'), '中国河南省郑州市【联通】');
  assert.equal(formatIpLocation('China, Henan (China Unicom)', 'en-US'), 'China, Henan (China Unicom)');
  assert.equal(formatIpLocation('United States (Cogent)', 'en-US'), 'United States (Cogent)');
  assert.equal(formatIpLocation('Китай, Хэнань (China Unicom)', 'ru-RU'), 'Китай, Хэнань (China Unicom)');
  // Non-Chinese locales must not perform half-baked Chinese word replacements
  assert.equal(formatIpLocation('澳大利亚', 'en-US'), '澳大利亚');
  assert.equal(formatIpLocation('澳大利亚', 'ru-RU'), '澳大利亚');
});

test('null, undefined and empty strings return empty string', () => {
  assert.equal(formatIpLocation(null, 'zh-TW'), '');
  assert.equal(formatIpLocation(undefined, 'zh-TW'), '');
  assert.equal(formatIpLocation('', 'zh-TW'), '');
  assert.equal(formatIpLocation('   ', 'zh-TW'), '');
});
