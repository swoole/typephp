package fetch

import (
	"strings"
	"testing"
)

func TestPHPSourceUsesPhpNet(t *testing.T) {
	repo := Repos["php-src"]
	if !strings.Contains(repo.URL, "php.net/distributions/php-") {
		t.Fatalf("expected php.net tarball URL, got %q", repo.URL)
	}
	if strings.Contains(repo.URL, "github.com") {
		t.Fatalf("php-src must not use github.com: %q", repo.URL)
	}
}
