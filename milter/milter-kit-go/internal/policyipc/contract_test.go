package policyipc

import (
	"encoding/json"
	"errors"
	"os"
	"testing"
)

func TestSharedBaselineVectors(t *testing.T) {
	data, err := os.ReadFile("../../contracts/vectors.json")
	if err != nil {
		t.Fatal(err)
	}
	var vectors struct {
		Request json.RawMessage   `json:"request"`
		Results []json.RawMessage `json:"results"`
		Invalid []string          `json:"invalid_results"`
	}
	if err := json.Unmarshal(data, &vectors); err != nil {
		t.Fatal(err)
	}
	var input evaluation
	if err := decodeStrict(vectors.Request, &input); err != nil {
		t.Fatal(err)
	}
	if input.Version != Version || input.Type != "evaluate" || validateSource(input.Source, DefaultLimits()) != nil {
		t.Fatal("invalid baseline evaluation")
	}
	validate := func(data []byte) error {
		var result finalResponse
		if err := decodeStrict(data, &result); err != nil {
			return err
		}
		if result.Version == nil || *result.Version != Version || result.ID == nil || *result.ID != input.ID || result.Type == nil || *result.Type != "result" || result.Decision == nil || result.Mutations == nil || result.Patches == nil || result.PayloadBytes == nil {
			return errors.New("missing/mismatched result fields")
		}
		return validateProposals(*result.Decision, *result.Mutations, *result.Patches, *result.PayloadBytes, input.Source, DefaultLimits(), false)
	}
	for _, value := range vectors.Results {
		if err := validate(value); err != nil {
			t.Fatal(err)
		}
	}
	for _, value := range vectors.Invalid {
		if err := validate([]byte(value)); err == nil {
			t.Fatal("accepted invalid baseline vector", value)
		}
	}
}
