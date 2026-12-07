--TEST--
Universal builtin normalization evaluates effectful receivers once and releases key producers before publication
--FILE--
<?php
class SyntaxReceiver {
    public static int $reads=0;
    public string $text {
        get { ++self::$reads; return 'ABCD'; }
    }
}
class SyntaxDrop {
    public function __destruct() { global $syntaxPublished;echo 'drop:',$syntaxPublished,"\n"; }
}
class SyntaxThrow { public function __destruct() { throw new RuntimeException('syntax-drop'); } }
function producedText(): string { global $syntaxProduced;++$syntaxProduced;return 'ABCD'; }
function producedKeys(): array { return ['key'=>new SyntaxDrop()]; }
function throwingKeys(): array { return ['key'=>new SyntaxThrow()]; }
function propertySyntax(SyntaxReceiver $box): string { return $box->text->substr(1,2)->lower(); }
function producerSyntax(): string { return producedText()->substr(1,2)->lower(); }
function invalidMethodHash(string $s): mixed { return $s->hash('invalid-algorithm'); }
function invalidFunctionHash(string $s): mixed { return hash('invalid-algorithm',$s); }
function main(): void {
    try { invalidMethodHash('data'); } catch (ValueError $e) { echo "method-hash-error", "\n"; }
    try { invalidFunctionHash('data'); } catch (ValueError $e) { echo "function-hash-error", "\n"; }
    global $syntaxProduced,$syntaxPublished;$syntaxProduced=0;
    echo propertySyntax(new SyntaxReceiver()),':',SyntaxReceiver::$reads,"\n";
    echo producerSyntax(),':',$syntaxProduced,"\n";
    $syntaxPublished='old';$syntaxPublished=producedKeys()->keys()->join('|');
    echo 'published:',$syntaxPublished,"\n";
    $syntaxPublished='before-throw';
    try {$syntaxPublished=throwingKeys()->keys()->join('|');}
    catch (Throwable $e) { echo $e->getMessage(),':',$syntaxPublished,"\n"; }
}
?>
--EXPECT--
method-hash-error
function-hash-error
bc:1
bc:1
drop:old
published:key
syntax-drop:before-throw
