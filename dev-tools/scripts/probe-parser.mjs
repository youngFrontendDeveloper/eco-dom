import PhpParser from 'php-parser';

const engine = new PhpParser({
  parser: { suppressErrors: false, version: '8.1' },
  ast: { withPositions: true }
});

const tests = {
  'PHP с переходом в HTML': `public static function example(): void {\n$value = 1;\n?>\n<div><?php echo $value; ?></div>\n<?php\n}`, 
  'PHP внутри HTML-атрибута': `public static function example(): void {\n$value = null;\n?>\n<div data-value="<?php echo $value ? 'yes' : 'no'; ?>"></div>\n<?php\n}`,
  'Оператор null coalescing': `public static function example(): void {\n$data = array();\n?>\n<div><?php echo esc_attr( (string) ( $data['uid'] ?? '' ) ); ?></div>\n<?php\n}`,
  'Шаблонный foreach и checked/disabled': `public static function example(): void {\n?>\n<div>\n<?php foreach ( $items as $key => $value ) : ?>\n<input <?php checked( ! empty( $value ) ); ?> <?php disabled( in_array( $key, $locked, true ) ); ?>>\n<?php endforeach; ?>\n</div>\n<?php\n}`
};

let failed = 0;
for (const [name, source] of Object.entries(tests)) {
  try {
    engine.parseCode(source, name);
    console.log(`OK   ${name}`);
  } catch (error) {
    failed += 1;
    console.error(`FAIL ${name}: ${error.message} (строка ${error.lineNumber ?? '?'})`);
  }
}
process.exitCode = failed ? 1 : 0;
