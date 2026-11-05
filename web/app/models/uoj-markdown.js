'use strict';

const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

try {
    const input = fs.readFileSync(0, 'utf8');
    if (Buffer.byteLength(input) > 8 * 1024 * 1024) {
        throw new Error('Input limit exceeded');
    }
    const request = JSON.parse(input);
    if (!Array.isArray(request.documents) || typeof request.slide !== 'boolean'
        || request.documents.some(document => typeof document !== 'string')
        || request.documents.reduce((size, document) => size + Buffer.byteLength(document), 0) > 1000000) {
        throw new Error('Invalid render request');
    }
    // Preserve UOJ maths, image, table and rating extensions from the backed-up parser.
    // Markdown is data in the context; it is never interpolated into JavaScript source.
    const context = vm.createContext({documents: request.documents, slide: request.slide});
    const parser = fs.readFileSync(path.join(__dirname, '../../js/marked.js'), 'utf8');
    vm.runInContext(parser, context, {filename: 'marked.js', timeout: 1000});
    const result = vm.runInContext(`
        if (slide) {
            marked.setOptions({
                getLangClass: function(lang) {
                    lang = lang.toLowerCase();
                    switch (lang) {
                        case 'c': return 'c';
                        case 'c++': return 'cpp';
                        case 'pascal': return 'pascal';
                        default: return lang;
                    }
                },
                getElementClass: function(token) {
                    return token.type === 'list_item_start' || token.type === 'loose_item_start'
                        ? 'fragment' : null;
                }
            });
        }
        documents.map(function(document) { return marked(document); });
    `, context, {filename: 'render-markdown.js', timeout: 3000});
    const output = JSON.stringify(result);
    if (Buffer.byteLength(output) > 16 * 1024 * 1024) {
        throw new Error('Output limit exceeded');
    }
    process.stdout.write(output);
} catch (error) {
    process.stderr.write('Markdown rendering failed.\n');
    process.exitCode = 1;
}
