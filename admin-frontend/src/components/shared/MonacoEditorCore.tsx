import { useEffect, useRef } from 'react';
import 'monaco-editor/editor/common/services/treeViewsDndService.js';
import 'monaco-editor/editor/contrib/anchorSelect/browser/anchorSelect.js';
import 'monaco-editor/editor/contrib/bracketMatching/browser/bracketMatching.js';
import 'monaco-editor/editor/contrib/clipboard/browser/clipboard.js';
import 'monaco-editor/editor/contrib/codelens/browser/codelensController.js';
import 'monaco-editor/editor/contrib/comment/browser/comment.js';
import 'monaco-editor/editor/contrib/contextmenu/browser/contextmenu.js';
import 'monaco-editor/editor/contrib/cursorUndo/browser/cursorUndo.js';
import 'monaco-editor/editor/contrib/dnd/browser/dnd.js';
import 'monaco-editor/editor/contrib/find/browser/findController.js';
import 'monaco-editor/editor/contrib/folding/browser/folding.js';
import 'monaco-editor/editor/contrib/format/browser/formatActions.js';
import 'monaco-editor/editor/contrib/gotoError/browser/gotoError.js';
import 'monaco-editor/editor/contrib/hover/browser/hoverContribution.js';
import 'monaco-editor/editor/contrib/indentation/browser/indentation.js';
import 'monaco-editor/editor/contrib/suggest/browser/suggestController.js';
import * as monaco from 'monaco-editor/editor/editor.api.js';
import 'monaco-editor/language/json/monaco.contribution.js';
import { createTokenizationSupport } from 'monaco-editor/languages/features/json/tokenization.js';
import 'monaco-editor/language/html/monaco.contribution.js';
import 'monaco-editor/languages/definitions/html/register.js';
import 'monaco-editor/languages/definitions/yaml/register.js';
import EditorWorker from 'monaco-editor/editor/editor.worker.js?worker';
import JsonWorker from 'monaco-editor/language/json/json.worker.js?worker';
import HtmlWorker from 'monaco-editor/language/html/html.worker.js?worker';
import {
  formatTemplate,
  getTemplateDiagnostics,
  type TemplateToolKind,
} from '@/lib/templateTools';

export type MonacoLanguage = 'json' | 'yaml' | 'html' | 'conf' | 'surfboard' | 'loon' | 'text';

interface MonacoEditorCoreProps {
  value: string;
  onChange: (value: string) => void;
  language: MonacoLanguage;
  height: string;
  readOnly?: boolean;
  isDark: boolean;
  templateTools?: TemplateToolKind | null;
  placeholder?: string;
  ariaLabel?: string;
  allowEmpty?: boolean;
}

const modelMetaMap = new WeakMap<
  monaco.editor.ITextModel,
  { toolKind?: TemplateToolKind | null; allowEmpty: boolean }
>();

let monacoConfigured = false;

function ensureMonacoSetup(): void {
  if (monacoConfigured) return;
  monacoConfigured = true;

  (
    globalThis as typeof globalThis & {
      MonacoEnvironment?: {
        getWorker: (_workerId: string, label: string) => Worker;
      };
    }
  ).MonacoEnvironment = {
    getWorker(_workerId: string, label: string) {
      if (label === 'json') return new JsonWorker();
      if (label === 'html') return new HtmlWorker();
      return new EditorWorker();
    },
  };

  monaco.editor.defineTheme('xboard-ocean-dark', {
    base: 'vs-dark',
    inherit: true,
    rules: [],
    colors: {
      'editor.background': '#080f1d',
      'editorGutter.background': '#0b1425',
      'editor.lineHighlightBackground': '#132138',
      'editorLineNumber.foreground': '#5a7294',
    },
  });

  monaco.editor.defineTheme('xboard-milk-light', {
    base: 'vs',
    inherit: true,
    rules: [],
    colors: {
      'editor.background': '#fffdf9',
      'editorGutter.background': '#f7f3eb',
      'editor.lineHighlightBackground': '#f3eee4',
      'editorLineNumber.foreground': '#9b9182',
    },
  });

  // Generic JSON forms need highlighting without fetching the schema worker when going offline.
  monaco.languages.register({ id: 'plugin-json' });
  monaco.languages.setTokensProvider('plugin-json', createTokenizationSupport(false));

  for (const id of ['surge-conf', 'surfboard-conf', 'loon-conf']) {
    monaco.languages.register({ id });
    const commentRules: monaco.languages.IMonarchLanguageRule[] =
      id === 'surfboard-conf'
        ? [
            [/^\s*[#;].*$/, 'comment'],
            [/^\s*\/\/.*$/, 'comment'],
          ]
        : [[/^\s*[#;].*$/, 'comment']];
    monaco.languages.setMonarchTokensProvider(id, {
      tokenizer: {
        root: [
          [/^#!.*$/, 'metatag'],
          ...commentRules,
          [/^\s*\[[^\]\n]+\]/, 'keyword'],
          [/^\s*[A-Za-z0-9_.-]+(?=\s*=)/, 'attribute.name'],
          [/\$[a-zA-Z_][a-zA-Z0-9_]*/, 'variable.predefined'],
          [/https?:\/\/[^\s,]+/, 'string'],
          [/"([^"\\]|\\.)*"/, 'string'],
          [/'([^'\\]|\\.)*'/, 'string'],
          [
            /\b(?:DOMAIN-SUFFIX|DOMAIN-KEYWORD|DOMAIN-SET|DOMAIN|IP-CIDR6|IP-CIDR|GEOIP|RULE-SET|USER-AGENT|URL-REGEX|PROCESS-NAME|DEST-PORT|SRC-IP|IN-PORT|PROTOCOL|AND|OR|NOT|FINAL)\b/,
            'keyword',
          ],
          [
            /\b(?:DIRECT|REJECT|REJECT-TINYGIF|REJECT-DROP|Proxy|select|url-test|fallback|load-balance|ssid)\b/,
            'type.identifier',
          ],
          [/\b(?:true|false)\b/i, 'keyword'],
          [/\b\d{1,3}(?:\.\d{1,3}){3}(?:\/\d{1,2})?\b/, 'number'],
          [/\b\d+(?:\.\d+)?\b/, 'number'],
          [/[=:,]/, 'delimiter'],
        ],
      },
    });
  }

  for (const [langId, fallbackKind] of [
    ['yaml', 'yaml'],
    ['surge-conf', 'conf'],
    ['surfboard-conf', 'surfboard'],
    ['loon-conf', 'loon'],
    ['json', 'json'],
  ] as const) {
    monaco.languages.registerDocumentFormattingEditProvider(langId, {
      provideDocumentFormattingEdits(model) {
        const meta = modelMetaMap.get(model);
        if (meta?.toolKind === null) return [];
        const toolKind = meta?.toolKind ?? fallbackKind;
        const allowEmpty = meta?.allowEmpty ?? false;
        const val = model.getValue();
        if (allowEmpty && !val.trim()) {
          return [];
        }
        try {
          const formatted = formatTemplate(toolKind, val, { allowEmpty });
          return [
            {
              range: model.getFullModelRange(),
              text: formatted,
            },
          ];
        } catch {
          return [];
        }
      },
    });
  }
}

function toMonacoLang(
  lang: MonacoLanguage,
  value: string,
  allowEmpty: boolean,
  generic: boolean,
): string {
  switch (lang) {
    case 'json':
      if (generic) return 'plugin-json';
      return allowEmpty && !value.trim() ? 'plaintext' : 'json';
    case 'yaml':
      return 'yaml';
    case 'html':
      return 'html';
    case 'loon':
      return 'loon-conf';
    case 'surfboard':
      return 'surfboard-conf';
    case 'conf':
      return 'surge-conf';
    default:
      return 'plaintext';
  }
}

function resolveToolKind(
  language: MonacoLanguage,
  templateTools?: TemplateToolKind | null,
): TemplateToolKind | undefined {
  if (templateTools === null) return undefined;
  if (templateTools) return templateTools;
  if (language === 'yaml' || language === 'conf' || language === 'surfboard' || language === 'loon') {
    return language;
  }
  return undefined;
}

function updateCustomMarkers(
  model: monaco.editor.ITextModel,
  language: MonacoLanguage,
  templateTools: TemplateToolKind | null | undefined,
  allowEmpty: boolean,
): void {
  const val = model.getValue();
  const targetLang = toMonacoLang(language, val, allowEmpty, templateTools === null);
  if (model.getLanguageId() !== targetLang) {
    monaco.editor.setModelLanguage(model, targetLang);
  }

  const toolKind = resolveToolKind(language, templateTools);
  if (!toolKind || language === 'html' || language === 'text') {
    monaco.editor.setModelMarkers(model, 'xboard-validator', []);
    return;
  }

  if (language === 'json' && toolKind !== 'singbox') {
    monaco.editor.setModelMarkers(model, 'xboard-validator', []);
    return;
  }

  const diagnostics = getTemplateDiagnostics(toolKind, val, { allowEmpty });
  const markers: monaco.editor.IMarkerData[] = diagnostics.map((d) => ({
    severity:
      d.severity === 'warning'
        ? monaco.MarkerSeverity.Warning
        : monaco.MarkerSeverity.Error,
    startLineNumber: d.startLineNumber,
    startColumn: d.startColumn,
    endLineNumber: d.endLineNumber,
    endColumn: d.endColumn,
    message: d.message,
  }));
  monaco.editor.setModelMarkers(model, 'xboard-validator', markers);
}

export default function MonacoEditorCore({
  value,
  onChange,
  language,
  height,
  readOnly = false,
  isDark,
  templateTools,
  placeholder,
  ariaLabel,
  allowEmpty = false,
}: MonacoEditorCoreProps) {
  const containerRef = useRef<HTMLDivElement>(null);
  const editorRef = useRef<monaco.editor.IStandaloneCodeEditor | null>(null);
  const modelRef = useRef<monaco.editor.ITextModel | null>(null);
  const onChangeRef = useRef(onChange);
  const syncingValue = useRef(false);
  const languageRef = useRef(language);
  const templateToolsRef = useRef(templateTools);
  const allowEmptyRef = useRef(allowEmpty);
  const markerTimerRef = useRef<number | null>(null);

  onChangeRef.current = onChange;
  languageRef.current = language;
  templateToolsRef.current = templateTools;
  allowEmptyRef.current = allowEmpty;

  useEffect(() => {
    ensureMonacoSetup();
    const container = containerRef.current;
    if (!container) return;

    const model = monaco.editor.createModel(
      value,
      toMonacoLang(language, value, allowEmpty, templateTools === null),
    );
    modelRef.current = model;
    modelMetaMap.set(model, { toolKind: templateTools, allowEmpty });

    const editor = monaco.editor.create(container, {
      model,
      theme: isDark ? 'xboard-ocean-dark' : 'xboard-milk-light',
      readOnly,
      placeholder,
      ...(ariaLabel ? { ariaLabel } : {}),
      automaticLayout: true,
      minimap: { enabled: false },
      scrollBeyondLastLine: false,
      fontSize: 13,
      lineHeight: 20,
      tabSize: 2,
      insertSpaces: true,
      wordWrap: 'off',
      folding: true,
      renderLineHighlight: 'line',
      padding: { top: 8, bottom: 8 },
    });
    editorRef.current = editor;

    updateCustomMarkers(model, language, templateTools, allowEmpty);

    const sub = model.onDidChangeContent(() => {
      const next = model.getValue();
      if (!syncingValue.current) onChangeRef.current(next);

      const targetLang = toMonacoLang(
        languageRef.current,
        next,
        allowEmptyRef.current,
        templateToolsRef.current === null,
      );
      if (model.getLanguageId() !== targetLang) {
        monaco.editor.setModelLanguage(model, targetLang);
      }

      if (markerTimerRef.current !== null) {
        window.clearTimeout(markerTimerRef.current);
      }
      markerTimerRef.current = window.setTimeout(() => {
        updateCustomMarkers(
          model,
          languageRef.current,
          templateToolsRef.current,
          allowEmptyRef.current,
        );
      }, 300);
    });

    return () => {
      if (markerTimerRef.current !== null) {
        window.clearTimeout(markerTimerRef.current);
      }
      sub.dispose();
      editor.dispose();
      model.dispose();
      editorRef.current = null;
      modelRef.current = null;
    };
    // Mount once per component instance; subsequent prop changes sync below.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    monaco.editor.setTheme(isDark ? 'xboard-ocean-dark' : 'xboard-milk-light');
  }, [isDark]);

  useEffect(() => {
    editorRef.current?.updateOptions({ readOnly });
  }, [readOnly]);

  useEffect(() => {
    const model = modelRef.current;
    if (!model) return;
    modelMetaMap.set(model, { toolKind: templateTools, allowEmpty });
    updateCustomMarkers(model, language, templateTools, allowEmpty);
  }, [language, templateTools, allowEmpty]);

  useEffect(() => {
    const model = modelRef.current;
    if (!model) return;
    if (model.getValue() !== value) {
      syncingValue.current = true;
      try {
        model.setValue(value);
      } finally {
        syncingValue.current = false;
      }
      updateCustomMarkers(
        model,
        languageRef.current,
        templateToolsRef.current,
        allowEmptyRef.current,
      );
    }
  }, [value]);

  return <div ref={containerRef} style={{ height }} className="w-full" />;
}
